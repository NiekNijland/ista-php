<?php

declare(strict_types=1);

namespace NiekNijland\Ista\Support;

enum AuthenticationStep: string
{
    case LoginPage = 'login page';
    case Credentials = 'credential submission';
    case OidcCallback = 'OIDC callback';
    case Session = 'session establishment';
}
