<?php

declare(strict_types=1);

namespace NiekNijland\Ista\Support;

enum RequestKind
{
    /** Top-level GET navigation, as typed or followed by a browser. */
    case Navigation;

    /** Top-level form POST navigation (Keycloak login, OIDC form_post callback). */
    case FormSubmission;

    /** XHR/fetch call to the JSON API. */
    case Api;
}
