<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Validator;

/**
 * The period of a member's savings statement in the portal. With no dates at all it is the last
 * three months; otherwise both dates are required, the start may not be after the end, neither may
 * be in the future, and the period may not be longer than five years.
 */
class StatementPeriodRequest extends FormRequest
{
    public const DEFAULT_MONTHS = 3;

    public const MAX_YEARS = 5;

    /**
     * On failure, go back to the statements page, where the form and the error are shown.
     *
     * @var string
     */
    protected $redirectRoute = 'portal.statements.index';

    public function authorize(): bool
    {
        return $this->user('member') !== null;
    }

    protected function prepareForValidation(): void
    {
        if (! $this->filled('from') && ! $this->filled('to')) {
            $this->merge(self::defaultPeriod());
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'from' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:today'],
        ];
    }

    /**
     * @return array<int, \Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $from = Carbon::createFromFormat('Y-m-d', (string) $this->input('from'))->startOfDay();
                $to = Carbon::createFromFormat('Y-m-d', (string) $this->input('to'))->startOfDay();

                if ($from->lt($to->subYears(self::MAX_YEARS))) {
                    $validator->errors()->add('from', 'A statement can cover at most '.self::MAX_YEARS.' years. Please choose a shorter period.');
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'from.required' => 'Choose the first day of the statement.',
            'to.required' => 'Choose the last day of the statement.',
            'from.date_format' => 'The start date is not a valid date.',
            'to.date_format' => 'The end date is not a valid date.',
            'from.before_or_equal' => 'The start date cannot be in the future.',
            'to.before_or_equal' => 'The end date cannot be in the future.',
            'to.after_or_equal' => 'The end date must be on or after the start date.',
        ];
    }

    public function from(): Carbon
    {
        return Carbon::createFromFormat('Y-m-d', (string) $this->validated('from'))->startOfDay();
    }

    public function to(): Carbon
    {
        return Carbon::createFromFormat('Y-m-d', (string) $this->validated('to'))->startOfDay();
    }

    /**
     * @return array{from: string, to: string}
     */
    public static function defaultPeriod(): array
    {
        $today = Carbon::today();

        return [
            'from' => $today->copy()->subMonthsNoOverflow(self::DEFAULT_MONTHS)->toDateString(),
            'to' => $today->toDateString(),
        ];
    }
}
