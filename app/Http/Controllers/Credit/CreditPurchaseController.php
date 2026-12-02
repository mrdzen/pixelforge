<?php

namespace App\Http\Controllers\Credit;

use App\Actions\Credit\BuyCredits;
use App\Http\Controllers\Controller;
use App\Http\Requests\Credit\StoreCreditPurchaseRequest;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

class CreditPurchaseController extends Controller
{
    /** A repeated purchase id adds nothing and gets the same answer. */
    public function store(StoreCreditPurchaseRequest $request, BuyCredits $buyCredits): RedirectResponse
    {
        $pack = $buyCredits->handle($request->user(), $request->purchaseId());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Added :amount to your balance.', ['amount' => $pack->formatRoundedDown()])]);

        return back();
    }
}
