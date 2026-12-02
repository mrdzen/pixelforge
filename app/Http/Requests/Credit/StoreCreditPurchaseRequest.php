<?php

namespace App\Http\Requests\Credit;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A "Buy credits" press. Only the purchase id comes from input: the pack size is
 * config, and the buyer is always the signed-in user.
 */
class StoreCreditPurchaseRequest extends FormRequest
{
    /** Any signed-in user may buy credits for themselves (the route requires `auth`). */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'purchase_id' => ['required', 'uuid'],
        ];
    }

    public function purchaseId(): string
    {
        return $this->string('purchase_id')->toString();
    }
}
