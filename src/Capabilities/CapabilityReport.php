<?php

namespace Mak8Tech\MobileWalletZm\Capabilities;

final readonly class CapabilityReport
{
    public function __construct(
        public Capability $capability,
        public CapabilityStatus $status,
        public string $reason,
        public bool $implemented,
    ) {}

    public function available(): bool
    {
        return $this->status === CapabilityStatus::AVAILABLE;
    }
}
