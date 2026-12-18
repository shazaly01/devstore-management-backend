<?php

namespace App\Services\WhatsAppGateway;

use App\Models\WhatsAppGatewaySession;
use App\Services\WhatsAppGateway\Contracts\WhatsAppDriverInterface;
use App\Services\WhatsAppGateway\Drivers\BaileysEvolutionDriver;
use App\Services\WhatsAppGateway\Drivers\WppConnectDriver;
use InvalidArgumentException;

class WhatsAppDriverFactory
{
    public function make(string $driver): WhatsAppDriverInterface
    {
        return match (strtolower($driver)) {
            WhatsAppGatewaySession::DRIVER_WPPCONNECT => app(WppConnectDriver::class),
            WhatsAppGatewaySession::DRIVER_BAILEYS    => app(BaileysEvolutionDriver::class),
            default => throw new InvalidArgumentException("Unsupported WhatsApp driver: {$driver}"),
        };
    }

    public function forSession(WhatsAppGatewaySession $session): WhatsAppDriverInterface
    {
        return $this->make($session->driver);
    }
}
