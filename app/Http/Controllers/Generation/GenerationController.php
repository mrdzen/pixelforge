<?php

namespace App\Http\Controllers\Generation;

use App\Actions\Generation\CreateGeneration;
use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Enums\GenerationStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Generation\EstimateGenerationRequest;
use App\Http\Requests\Generation\StoreGenerationRequest;
use App\Models\Generation;
use App\Services\Pixelforge\PricingCache;
use App\Services\Pixelforge\PricingCalculator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class GenerationController extends Controller
{
    /**
     * Minimal history so the redirect after submitting lands somewhere; the full
     * page (status detail, polling, images) arrives in Phase 4.
     */
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Generation::class);

        $generations = $request->user()->generations()
            ->latest('id')
            ->paginate(20)
            ->through(fn (Generation $generation) => [
                'id' => $generation->uuid,
                'status' => $generation->status->value,
                'prompt' => $generation->prompt,
                'size' => $generation->size->value,
                'quality' => $generation->quality->value,
                'estimatedCost' => $generation->estimatedCharge()->toAmount(roundUp: true),
                'errorMessage' => $generation->status === GenerationStatus::Failed ? $generation->error_message : null,
                'createdAt' => $generation->created_at->toIso8601String(),
            ]);

        return Inertia::render('generations/Index', [
            'generations' => $generations,
        ]);
    }

    /**
     * The generate form with a price preview computed on the server from the query
     * string. Reads only the cached pricing copy — never calls Pixelforge.
     */
    public function create(EstimateGenerationRequest $request, PricingCache $pricingCache, PricingCalculator $calculator): Response
    {
        $pricing = $pricingCache->current();

        $estimate = $pricing === null ? null : $calculator->estimate(
            $pricing,
            $request->characters(),
            $request->size(),
            $request->quality(),
            $request->references(),
            (int) config('pixelforge.markup_bps'),
        );

        return Inertia::render('generations/Create', [
            'options' => [
                'sizes' => array_column(GenerationSize::cases(), 'value'),
                'qualities' => array_column(GenerationQuality::cases(), 'value'),
                'maxPromptLength' => 4000,
                'maxReferenceImages' => 4,
            ],
            'estimate' => $estimate === null ? null : [
                'max' => $estimate->max->toAmount(roundUp: true),
                'min' => $estimate->min->toAmount(roundUp: true),
            ],
            'activeCount' => $request->user()->generations()->unfinished()->count(),
            'activeLimit' => (int) config('pixelforge.user_active_limit'),
        ]);
    }

    public function store(StoreGenerationRequest $request, CreateGeneration $createGeneration): RedirectResponse
    {
        $createGeneration->handle(
            $request->user(),
            $request->prompt(),
            $request->size(),
            $request->quality(),
            $request->referenceImages(),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Generation queued.')]);

        return to_route('generations.index');
    }
}
