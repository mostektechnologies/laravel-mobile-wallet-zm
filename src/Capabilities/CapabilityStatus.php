<?php

namespace Mak8Tech\MobileWalletZm\Capabilities;

enum CapabilityStatus: string
{
    case AVAILABLE = 'available';
    case UNVERIFIED = 'unverified';
    case NOT_IMPLEMENTED = 'not_implemented';
    case NOT_CONFIGURED = 'not_configured';
    case DISABLED = 'disabled';
    case UNSUPPORTED = 'unsupported';
}
