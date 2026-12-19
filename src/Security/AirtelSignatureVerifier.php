<?php

namespace Mak8Tech\MobileWalletZm\Security;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Mak8Tech\MobileWalletZm\Contracts\SignatureVerifier;

class AirtelSignatureVerifier implements SignatureVerifier
{
    /**
     * Create a new Airtel signature verifier instance.
     *
     * Airtel Zambia sends the signature as a "hash" field in the callback body.
     * It is Base64(HMAC-SHA256(transaction JSON, callback private key)).
     */
    public function __construct(
        /**
         * The client ID for Airtel API
         */
        protected string $clientId,
        /**
         * The callback private key shown in the Airtel application settings
         */
        protected string $secretKey,
    ) {}

    public function verifySignature(Request $request): bool
    {
        if (trim($this->secretKey) === '') {
            return false;
        }

        try {
            $content = $request->getContent();
            $payload = json_decode($content, true);

            if (! is_array($payload) || ! is_string($payload['hash'] ?? null) || $payload['hash'] === '') {
                Log::warning('Airtel callback hash missing');

                return false;
            }

            $transaction = $payload['transaction'] ?? null;
            if (! is_array($transaction)) {
                Log::warning('Airtel callback transaction missing');

                return false;
            }

            $candidates = [
                json_encode($transaction, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                json_encode($transaction),
            ];

            foreach ($candidates as $candidate) {
                if (! is_string($candidate)) {
                    continue;
                }
                $expected = base64_encode(hash_hmac('sha256', $candidate, $this->secretKey, true));
                if (hash_equals($expected, $payload['hash'])) {
                    return true;
                }
            }

            Log::warning('Airtel callback hash verification failed');

            return false;
        } catch (\Exception $e) {
            Log::error('Error verifying Airtel callback hash: '.$e->getMessage(), [
                'exception' => $e,
            ]);

            return false;
        }
    }
}
