<?php

namespace Mak8Tech\MobileWalletZm\Capabilities;

enum Capability: string
{
    case COLLECTION = 'collection';
    case COLLECTION_STATUS = 'collection_status';
    case DISBURSEMENT = 'disbursement';
    case DISBURSEMENT_STATUS = 'disbursement_status';
    case REFUND = 'refund';
    case REVERSAL = 'reversal';
    case BALANCE = 'balance';
    case WEBHOOK = 'webhook';
    case RECONCILIATION = 'reconciliation';
}
