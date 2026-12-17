<?php

namespace Mak8Tech\MobileWalletZm\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Mak8Tech\MobileWalletZm\Exceptions\InvalidTransactionException;
use Mak8Tech\MobileWalletZm\Facades\MobileWallet;
use Mak8Tech\MobileWalletZm\Models\WalletTransaction;

class MobileWalletController extends Controller
{
    public function initiatePayment(Request $request)
    {
        $input = $request->validate([
            'phone_number' => 'required|string|max:32',
            'amount' => 'required|numeric|min:1|max:99999999.99|decimal:0,2',
            'provider' => 'sometimes|string|in:mtn,airtel,zamtel',
            'reference' => 'required|string|max:128',
            'narration' => 'sometimes|string|max:128',
        ]);

        // The host must verify checkout ownership, price and payment eligibility.
        Gate::authorize('mobile-wallet.collect', [$input]);
        $key = hash('sha256', json_encode([$request->user()->getAuthIdentifier(), $input['reference']], JSON_THROW_ON_ERROR));

        try {
            return response()->json(MobileWallet::provider($input['provider'] ?? null)->requestPaymentOnce(
                $key, $input['phone_number'], $input['amount'], $input['reference'], $input['narration'] ?? null
            ));
        } catch (InvalidTransactionException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->getCode());
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => 'Collection outcome unresolved. Reuse the same checkout reference.'], 503);
        }
    }

    public function checkStatus(Request $request, string $transactionId)
    {
        $transaction = WalletTransaction::where('transaction_id', $transactionId)->firstOrFail();
        Gate::authorize('mobile-wallet.view', $transaction);

        return response()->json($transaction->only(['transaction_id', 'provider', 'status', 'amount', 'currency']));
    }
}
