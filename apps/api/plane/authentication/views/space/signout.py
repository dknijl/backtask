# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

# Django imports
from django.views import View
from django.http import HttpResponseRedirect
from django.utils import timezone

# Module imports
from plane.authentication.utils.host import base_host, user_ip
from plane.authentication.utils.login import user_logout
from plane.utils.path_validator import get_safe_redirect_url


class SignOutAuthSpaceEndpoint(View):
    def post(self, request):
        next_path = request.POST.get("next_path")

        user = request.user
        if user.is_authenticated:
            user.last_logout_ip = user_ip(request=request)
            user.last_logout_time = timezone.now()
            user.save(update_fields=["last_logout_ip", "last_logout_time", "updated_at"])
        user_logout(request)
        url = get_safe_redirect_url(base_url=base_host(request=request, is_space=True), next_path=next_path)
        return HttpResponseRedirect(url)
