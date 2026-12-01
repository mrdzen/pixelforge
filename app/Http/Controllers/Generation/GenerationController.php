<?php

namespace App\Http\Controllers\Generation;

use App\Actions\Generation\CreateGeneration;
use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Http\Controllers\Controller;
use App\Http\Requests\Generation\EstimateGenerationRequest;
use App\Http\Requests\Generation\StoreGenerationRequest;
use App\Http\Resources\GenerationResource;
use App\Models\Generation;
use App\Services\Pixelforge\PricingCache;
use App\Services\Pixelforge\PricingCalculator;
use App\Support\GenerationQueue;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class GenerationController extends Controller
{
    /**
     * The user's history, newest first. The page polls `generations` and `hasActive`
     * with partial reloads while anything is unfinished.
     */
    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Generation::class);

        $user = $request->user();
        $queue = new GenerationQueue;

        $generations = $user->generations()
            ->latest('id')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (Generation $generation) => (new GenerationResource($generation, $queue))->resolve($request));

        return Inertia::render('generations/Index', [
            'generations' => $generations,
            'hasActive' => $user->generations()->unfinished()->exists(),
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
