# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

from django.urls import path

from .laravel_oauth import oauth_route
from .views import (
    CSRFTokenEndpoint,
    ForgotPasswordEndpoint,
    SetUserPasswordEndpoint,
    ResetPasswordEndpoint,
    ChangePasswordEndpoint,
    # App
    EmailCheckEndpoint,
    GitLabCallbackEndpoint,
    GitLabOauthInitiateEndpoint,
    GitHubCallbackEndpoint,
    GitHubOauthInitiateEndpoint,
    GoogleCallbackEndpoint,
    GoogleOauthInitiateEndpoint,
    MagicGenerateEndpoint,
    MagicSignInEndpoint,
    MagicSignUpEndpoint,
    SignInAuthEndpoint,
    SignOutAuthEndpoint,
    SignUpAuthEndpoint,
    ForgotPasswordSpaceEndpoint,
    ResetPasswordSpaceEndpoint,
    # Space
    EmailCheckSpaceEndpoint,
    GitLabCallbackSpaceEndpoint,
    GitLabOauthInitiateSpaceEndpoint,
    GitHubCallbackSpaceEndpoint,
    GitHubOauthInitiateSpaceEndpoint,
    GoogleCallbackSpaceEndpoint,
    GoogleOauthInitiateSpaceEndpoint,
    MagicGenerateSpaceEndpoint,
    MagicSignInSpaceEndpoint,
    MagicSignUpSpaceEndpoint,
    SignInAuthSpaceEndpoint,
    SignUpAuthSpaceEndpoint,
    SignOutAuthSpaceEndpoint,
    GiteaCallbackEndpoint,
    GiteaOauthInitiateEndpoint,
    GiteaCallbackSpaceEndpoint,
    GiteaOauthInitiateSpaceEndpoint,
)

urlpatterns = [
    # credentials
    path("sign-in/", SignInAuthEndpoint.as_view(), name="sign-in"),
    path("sign-up/", SignUpAuthEndpoint.as_view(), name="sign-up"),
    path("spaces/sign-in/", SignInAuthSpaceEndpoint.as_view(), name="space-sign-in"),
    path("spaces/sign-up/", SignUpAuthSpaceEndpoint.as_view(), name="space-sign-up"),
    # signout
    path("sign-out/", SignOutAuthEndpoint.as_view(), name="sign-out"),
    path("spaces/sign-out/", SignOutAuthSpaceEndpoint.as_view(), name="space-sign-out"),
    # csrf token
    path("get-csrf-token/", CSRFTokenEndpoint.as_view(), name="get_csrf_token"),
    # Magic sign in
    path("magic-generate/", MagicGenerateEndpoint.as_view(), name="magic-generate"),
    path("magic-sign-in/", MagicSignInEndpoint.as_view(), name="magic-sign-in"),
    path("magic-sign-up/", MagicSignUpEndpoint.as_view(), name="magic-sign-up"),
    path(
        "spaces/magic-generate/",
        MagicGenerateSpaceEndpoint.as_view(),
        name="space-magic-generate",
    ),
    path(
        "spaces/magic-sign-in/",
        MagicSignInSpaceEndpoint.as_view(),
        name="space-magic-sign-in",
    ),
    path(
        "spaces/magic-sign-up/",
        MagicSignUpSpaceEndpoint.as_view(),
        name="space-magic-sign-up",
    ),
    ## Google Oauth
    path("google/", oauth_route(GoogleOauthInitiateEndpoint, "google"), name="google-initiate"),
    path("google/callback/", oauth_route(GoogleCallbackEndpoint, "google", callback=True), name="google-callback"),
    path(
        "spaces/google/",
        oauth_route(GoogleOauthInitiateSpaceEndpoint, "google", "space"),
        name="space-google-initiate",
    ),
    path(
        "spaces/google/callback/",
        oauth_route(GoogleCallbackSpaceEndpoint, "google", "space", callback=True),
        name="space-google-callback",
    ),
    ## Github Oauth
    path("github/", oauth_route(GitHubOauthInitiateEndpoint, "github"), name="github-initiate"),
    path("github/callback/", oauth_route(GitHubCallbackEndpoint, "github", callback=True), name="github-callback"),
    path(
        "spaces/github/",
        oauth_route(GitHubOauthInitiateSpaceEndpoint, "github", "space"),
        name="space-github-initiate",
    ),
    path(
        "spaces/github/callback/",
        oauth_route(GitHubCallbackSpaceEndpoint, "github", "space", callback=True),
        name="space-github-callback",
    ),
    ## Gitlab Oauth
    path("gitlab/", oauth_route(GitLabOauthInitiateEndpoint, "gitlab"), name="gitlab-initiate"),
    path("gitlab/callback/", oauth_route(GitLabCallbackEndpoint, "gitlab", callback=True), name="gitlab-callback"),
    path(
        "spaces/gitlab/",
        oauth_route(GitLabOauthInitiateSpaceEndpoint, "gitlab", "space"),
        name="space-gitlab-initiate",
    ),
    path(
        "spaces/gitlab/callback/",
        oauth_route(GitLabCallbackSpaceEndpoint, "gitlab", "space", callback=True),
        name="space-gitlab-callback",
    ),
    # Email Check
    path("email-check/", EmailCheckEndpoint.as_view(), name="email-check"),
    path("spaces/email-check/", EmailCheckSpaceEndpoint.as_view(), name="email-check"),
    # Password
    path("forgot-password/", ForgotPasswordEndpoint.as_view(), name="forgot-password"),
    path(
        "reset-password/<uidb64>/<token>/",
        ResetPasswordEndpoint.as_view(),
        name="forgot-password",
    ),
    path(
        "spaces/forgot-password/",
        ForgotPasswordSpaceEndpoint.as_view(),
        name="space-forgot-password",
    ),
    path(
        "spaces/reset-password/<uidb64>/<token>/",
        ResetPasswordSpaceEndpoint.as_view(),
        name="space-forgot-password",
    ),
    path("change-password/", ChangePasswordEndpoint.as_view(), name="forgot-password"),
    path("set-password/", SetUserPasswordEndpoint.as_view(), name="set-password"),
    ## Gitea Oauth
    path("gitea/", oauth_route(GiteaOauthInitiateEndpoint, "gitea"), name="gitea-initiate"),
    path("gitea/callback/", oauth_route(GiteaCallbackEndpoint, "gitea", callback=True), name="gitea-callback"),
    path(
        "spaces/gitea/",
        oauth_route(GiteaOauthInitiateSpaceEndpoint, "gitea", "space"),
        name="space-gitea-initiate",
    ),
    path(
        "spaces/gitea/callback/",
        oauth_route(GiteaCallbackSpaceEndpoint, "gitea", "space", callback=True),
        name="space-gitea-callback",
    ),
]
