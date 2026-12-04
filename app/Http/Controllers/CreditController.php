<?php

namespace App\Http\Controllers;

use App\Services\CreditLedger;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class CreditController extends Controller
{
    /** Dollar amounts on offer. Purchases are simulated: no payment is taken. */
    public const PACKS = [5, 10, 25, 50];

    public function index(Request $request): Response
    {
        return Inertia::render('Credits/Index', [
            'packs' => self::PACKS,
            'transactions' => $request->user()->creditTransactions()
                ->latest('id')
                ->paginate(25, ['id', 'generation_id', 'type', 'amount_nano', 'description', 'created_at']),
        ]);
    }

    public function store(Request $request, CreditLedger $ledger): RedirectResponse
    {
        $validated = $request->validate(['amount' => ['required', 'integer', Rule::in(self::PACKS)]]);

        $ledger->purchase($request->user(), Money::fromDollars($validated['amount']));

        return back()->with('success', "Added \${$validated['amount']}.00 in credits.");
    }
}
