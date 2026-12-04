<?php

namespace App\Http\Controllers;

use App\Enums\GenerationStatus;
use App\Http\Requests\StoreGenerationRequest;
use App\Http\Resources\GenerationResource;
use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Models\User;
use App\Services\CreditLedger;
use App\Services\GenerationSync;
use App\Services\Pixelforge\CostCalculator;
use App\Services\Pixelforge\PixelforgeClient;
use App\Services\Pixelforge\PricingCatalog;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class GenerationController extends Controller
{
    public function index(Request $request, PricingCatalog $pricing): Response
    {
        $generations = $request->user()->generations()->latest('id')->paginate(12);

        return Inertia::render('Generations/Index', [
            'generations' => GenerationResource::collection($generations),
            'pricing' => fn () => rescue(fn () => $pricing->current(), null, report: true),
            'markupPercent' => config('pixelforge.markup_percent'),
            'sizes' => StoreGenerationRequest::SIZES,
            'qualities' => StoreGenerationRequest::QUALITIES,
        ]);
    }

    public function store(StoreGenerationRequest $request, PricingCatalog $pricing, CostCalculator $costs, CreditLedger $ledger): RedirectResponse
    {
        $data = $request->validated();
        $data['reference_images'] = array_values($data['reference_images'] ?? []);

        try {
            $estimate = $costs->estimate($pricing->current(), $data['prompt'], $data['size'], $data['quality'], count($data['reference_images']));
        } catch (Throwable $e) {
            report($e);

            throw ValidationException::withMessages(['prompt' => 'We could not load Pixelforge\'s prices, so we can\'t price this generation yet. Please try again shortly.']);
        }

        $markup = config('pixelforge.markup_percent');

        $generation = DB::transaction(function () use ($request, $data, $estimate, $markup, $ledger) {
            // Lock the user so two quick submissions can't both spend the same credits.
            $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $maxCost = Money::withMarkup($estimate['high'], $markup);

            if ($user->balance_nano < $maxCost) {
                throw ValidationException::withMessages([
                    'balance' => sprintf(
                        'This generation can cost up to $%s and your balance is $%s. Buy credits to continue.',
                        Money::toDecimal($maxCost),
                        Money::toDecimal($user->balance_nano),
                    ),
                ]);
            }

            $generation = $user->generations()->create([
                ...$data,
                'status' => GenerationStatus::Pending,
                'idempotency_key' => (string) Str::uuid(),
                'estimated_cost_nano' => Money::withMarkup($estimate['expected'], $markup),
                'max_cost_nano' => $maxCost,
            ]);

            $ledger->hold($generation);

            return $generation;
        });

        SubmitGeneration::dispatch($generation);

        return to_route('generations.index');
    }

    /** Ask Pixelforge directly, for when a webhook seems to be late. */
    public function refresh(Request $request, Generation $generation, PixelforgeClient $client, GenerationSync $sync): RedirectResponse
    {
        abort_unless($generation->user_id === $request->user()->id, 404);

        if ($generation->pixelforge_id !== null && ! $generation->status->isFinal()) {
            rescue(fn () => $sync->apply($generation, $client->getGeneration($generation->pixelforge_id)));
        }

        return back();
    }
}
