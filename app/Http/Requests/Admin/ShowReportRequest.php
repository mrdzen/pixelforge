<?php

namespace App\Http\Requests\Admin;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use InvalidArgumentException;

/**
 * The admin report's inclusive range of UTC days. Either end may be left out or
 * empty: the range then ends today and spans pixelforge.report.default_days.
 */
class ShowReportRequest extends FormRequest
{
    /** Access is checked by the route's `can:view-admin-report` middleware. */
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
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /**
     * Checked on the resolved range, so a missing end is compared too. The error goes
     * on a field the admin filled in: end_date when given, start_date otherwise.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $field = $this->filled('end_date') ? 'end_date' : 'start_date';
                $max = (int) config('pixelforge.usage.sync_days');

                if ($this->endDate()->lessThan($this->startDate())) {
                    $validator->errors()->add($field, 'The end date must be on or after the start date.');
                } elseif ($this->startDate()->diffInDays($this->endDate()) + 1 > $max) {
                    $validator->errors()->add($field, "The range may span at most {$max} days.");
                }
            },
        ];
    }

    public function startDate(): CarbonImmutable
    {
        $start = $this->input('start_date');

        return is_string($start)
            ? self::day($start)
            : $this->endDate()->subDays((int) config('pixelforge.report.default_days') - 1);
    }

    public function endDate(): CarbonImmutable
    {
        $end = $this->input('end_date');

        return is_string($end) ? self::day($end) : now()->startOfDay();
    }

    /**
     * Back to the report the admin came from; a typed or bookmarked URL has no such
     * page, so it lands on the default range instead of somewhere unrelated.
     */
    protected function getRedirectUrl(): string
    {
        $report = route('admin.report.index');
        $previous = url()->previous();

        return str_starts_with($previous, $report) ? $previous : $report;
    }

    private static function day(string $date): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', $date, 'UTC')
            ?: throw new InvalidArgumentException("Not a Y-m-d date: [{$date}].");
    }
}
