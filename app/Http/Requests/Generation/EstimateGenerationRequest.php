<?php

namespace App\Http\Requests\Generation;

use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Models\Generation;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The generate page's query string, from which the price preview is computed.
 */
class EstimateGenerationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Generation::class) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'size' => ['sometimes', Rule::enum(GenerationSize::class)],
            'quality' => ['sometimes', Rule::enum(GenerationQuality::class)],
            'characters' => ['sometimes', 'integer', 'min:0', 'max:4000'],
            'references' => ['sometimes', 'integer', 'min:0', 'max:4'],
        ];
    }

    public function size(): GenerationSize
    {
        return GenerationSize::tryFrom((string) $this->validated('size')) ?? GenerationSize::Square;
    }

    public function quality(): GenerationQuality
    {
        return GenerationQuality::tryFrom((string) $this->validated('quality')) ?? GenerationQuality::Medium;
    }

    public function characters(): int
    {
        return (int) $this->validated('characters', 0);
    }

    public function references(): int
    {
        return (int) $this->validated('references', 0);
    }
}
