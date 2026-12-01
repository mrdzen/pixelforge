<?php

namespace App\Http\Requests\Generation;

use App\Enums\GenerationQuality;
use App\Enums\GenerationSize;
use App\Models\Generation;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreGenerationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Generation::class) ?? false;
    }

    /**
     * Mirrors Pixelforge's own limits (4,000 characters, at most 4 reference images),
     * so a request we accept is never rejected by Pixelforge for its shape.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'prompt' => ['required', 'string', 'max:4000'],
            'size' => ['required', Rule::enum(GenerationSize::class)],
            'quality' => ['required', Rule::enum(GenerationQuality::class)],
            'reference_images' => ['sometimes', 'array', 'list', 'max:4'],
            'reference_images.*' => ['required', 'url:http,https', 'max:2048', 'distinct'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['reference_images.*' => 'reference image URL'];
    }

    public function prompt(): string
    {
        return $this->string('prompt')->toString();
    }

    public function size(): GenerationSize
    {
        return GenerationSize::from($this->string('size')->toString());
    }

    public function quality(): GenerationQuality
    {
        return GenerationQuality::from($this->string('quality')->toString());
    }

    /** @return list<string> */
    public function referenceImages(): array
    {
        return array_values(array_filter($this->array('reference_images'), is_string(...)));
    }
}
