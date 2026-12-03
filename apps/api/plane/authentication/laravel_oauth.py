# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

import os
import re

from django.conf import settings
from django.db import DatabaseError, IntegrityError, transaction
from django.http import HttpResponseRedirect
from django.utils import timezone
from django.views import View
from django.views.decorators.debug import sensitive_variables

from plane.authentication.adapter.base import Adapter
from plane.authentication.adapter.error import AUTHENTICATION_ERROR_CODES, AuthenticationException
from plane.authentication.laravel_bridge import SessionAuthorityUnavailable, private_post
from plane.authentication.utils.host import base_host
from plane.authentication.utils.login import user_login
from plane.authentication.utils.redirection_path import get_redirection_path
from plane.authentication.utils.user_auth_workflow import post_user_auth_workflow
from plane.db.models import Account, User
from plane.license.models import Instance
from plane.license.utils.instance_value import get_configuration_value
from plane.utils.path_validator import get_safe_redirect_url, validate_next_path


def auth_error(code):
    return AuthenticationException(error_code=AUTHENTICATION_ERROR_CODES[code], error_message=code)


@sensitive_variables()
def provider_settings(provider):
    name = provider.upper()
    keys = {
        "enabled": (f"IS_{name}_ENABLED", "0"),
        "client_id": (f"{name}_CLIENT_ID", ""),
        "client_secret": (f"{name}_CLIENT_SECRET", ""),
    }
    if provider in ("gitlab", "gitea"):
        keys["host"] = (f"{name}_HOST", "https://gitlab.com" if provider == "gitlab" else "")
    if provider == "github":
        keys["organization"] = ("GITHUB_ORGANIZATION_ID", "")
    values = get_configuration_value(
        [{"key": key, "default": os.getenv(key, default)} for key, default in keys.values()]
    )
    resolved = dict(zip(keys, values, strict=True))
    resolved["enabled"] = resolved["enabled"] == "1"
    return resolved


class VerifiedOAuthAccount(Adapter):
    """Apply Plane's signup/invitation policy to a verified Laravel provider result."""

    def __init__(self, request, provider, surface, identity, tokens):
        super().__init__(request, provider, post_user_auth_workflow if surface == "app" else None)
        self.subject = identity["subject"]
        self.issuer = identity["issuer"]
        self.set_token_data(tokens)
        self.set_user_data(
            {
                "email": identity["email"],
                "user": {
                    "is_password_autoset": True,
                    "first_name": identity["first_name"],
                    "last_name": identity["last_name"],
                    "avatar": identity["avatar"],
                },
            }
        )

    def rejected(self):
        return auth_error(f"{self.provider.upper()}_OAUTH_PROVIDER_ERROR")

    @sensitive_variables()
    def complete(self):
        email = self.sanitize_email(self.user_data["email"])
        try:
            try:
                return self._complete_locked(email)
            except IntegrityError as exc:
                # An overlapping first sign-in may commit this mailbox after our initial read.
                # PostgreSQL releases the failed transaction before we lock and check its owner.
                if getattr(exc.__cause__, "sqlstate", None) != "23505" or not User.objects.filter(email=email).exists():
                    raise
                return self._complete_locked(email)
        except IntegrityError:
            raise self.rejected() from None
        except DatabaseError:
            # Database exceptions can quote the provider's token column values.
            raise SessionAuthorityUnavailable from None

    @transaction.atomic
    def _complete_locked(self, email):
        user = User.objects.select_for_update().filter(email=email).first()
        link = (
            Account.objects.select_for_update().filter(provider=self.provider, provider_account_id=self.subject).first()
        )
        if link and (
            not user or link.user_id != user.pk or link.metadata.get("plane_oauth_issuer", self.issuer) != self.issuer
        ):
            raise self.rejected()
        return self.complete_login_or_signup()

    def create_update_account(self, user):
        fields = {
            key: self.token_data.get(key)
            for key in ("access_token", "refresh_token", "access_token_expired_at", "refresh_token_expired_at")
        }
        fields["id_token"] = self.token_data.get("id_token") or ""
        fields["last_connected_at"] = timezone.now()
        link, created = Account.objects.select_for_update().get_or_create(
            provider=self.provider,
            provider_account_id=self.subject,
            defaults={**fields, "user": user, "metadata": {"plane_oauth_issuer": self.issuer}},
        )
        if not created:
            if link.user_id != user.pk or link.metadata.get("plane_oauth_issuer", self.issuer) != self.issuer:
                raise self.rejected()
            fields["metadata"] = {**link.metadata, "plane_oauth_issuer": self.issuer}
            Account.objects.filter(pk=link.pk).update(**fields, updated_at=timezone.now())


class LaravelOAuthView(View):
    provider = None
    surface = None
    callback = False

    @sensitive_variables()
    def get(self, request):
        provider = self.provider
        surface = self.surface
        next_path = validate_next_path(request.GET.get("next_path")) if not self.callback else ""
        key = f"oauth_binding_{provider}"
        try:
            if not Instance.objects.values_list("is_setup_done", flat=True).first():
                raise auth_error("INSTANCE_NOT_CONFIGURED")
            if self.callback and not request.session.get(key):
                raise auth_error(f"{provider.upper()}_OAUTH_PROVIDER_ERROR")
            data = {
                "provider": provider,
                "config": provider_settings(provider),
                "surface": surface,
                "redirect_uri": request.build_absolute_uri(f"/auth/{provider}/callback/"),
            }
            if self.callback:
                data.update(state=request.GET.get("state"), binding=request.session[key], code=request.GET.get("code"))
            else:
                data["next_path"] = next_path
            response = private_post("oauth-callback" if self.callback else "oauth-start", body=data, read_timeout=25)
            if response.status_code not in (200, 422):
                raise SessionAuthorityUnavailable
            try:
                result = response.json()
            except ValueError:
                raise SessionAuthorityUnavailable from None
            if not isinstance(result, dict):
                raise SessionAuthorityUnavailable
            if self.callback and result.get("surface") in ("space", "app"):
                surface = result["surface"]
                next_path = validate_next_path(result.get("next_path"))
                request.session.pop(key, None)
            if response.status_code == 422:
                code = result.get("error")
                if not isinstance(code, str) or code not in AUTHENTICATION_ERROR_CODES:
                    raise SessionAuthorityUnavailable
                raise auth_error(code)
            if not self.callback:
                if (
                    not isinstance(result.get("url"), str)
                    or not isinstance(result.get("binding"), str)
                    or not re.fullmatch("[0-9a-f]{64}", result["binding"])
                ):
                    raise SessionAuthorityUnavailable
                request.session.cycle_key()
                request.session[key] = result["binding"]
                request.session.set_expiry(600)
                return HttpResponseRedirect(result["url"])
            identity, tokens = result.get("identity"), result.get("tokens")
            if (
                result.get("surface") not in ("app", "space")
                or not isinstance(result.get("next_path"), str)
                or not isinstance(identity, dict)
                or not all(
                    isinstance(identity.get(key), str)
                    for key in ("subject", "email", "issuer", "first_name", "last_name", "avatar")
                )
                or not isinstance(tokens, dict)
                or not isinstance(tokens.get("access_token"), str)
            ):
                raise SessionAuthorityUnavailable
            user = VerifiedOAuthAccount(request, provider, surface, identity, tokens).complete()
            user_login(request, user, is_app=surface == "app", is_space=surface == "space")
            origin = base_host(request, is_app=surface == "app", is_space=surface == "space")
            if surface == "space":
                return HttpResponseRedirect(origin.rstrip("/") + (next_path or "/"))
            if provider == "gitea":
                path = next_path or validate_next_path("/" + get_redirection_path(user))
                return HttpResponseRedirect(origin.rstrip("/") + path)
            return HttpResponseRedirect(get_safe_redirect_url(origin, next_path or get_redirection_path(user)))
        except AuthenticationException as exc:
            origin = base_host(request, is_app=surface == "app", is_space=surface == "space")
            return HttpResponseRedirect(get_safe_redirect_url(origin, next_path, exc.get_error_dict()))


def oauth_route(legacy, provider, surface="app", *, callback=False):
    django_view = legacy.as_view()
    laravel_view = LaravelOAuthView.as_view(provider=provider, surface=surface, callback=callback)

    def dispatch(request, *args, **kwargs):
        if settings.PLANE_USER_AUTH_DRIVER != "laravel":
            return django_view(request, *args, **kwargs)
        response = laravel_view(request, *args, **kwargs)
        response["Cache-Control"] = "no-store"
        response["Referrer-Policy"] = "no-referrer"
        return response

    return dispatch
