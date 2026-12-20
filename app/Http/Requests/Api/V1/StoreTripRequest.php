<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\StoreTripRequest as WebStoreTripRequest;

/**
 * A trip request from the mobile app: the web form's rules for one trip on
 * one date. Recurring requests (a date range) are not in the app's v1, so
 * is_recurring must be left out or false.
 */
class StoreTripRequest extends WebStoreTripRequest
{
    public function rules(): array
    {
        $rules = parent::rules();
        unset($rules['recurring_start_date'], $rules['recurring_end_date'], $rules['group_name']);

        return [
            ...$rules,
            'is_recurring' => 'sometimes|declined',
        ];
    }

    public function messages(): array
    {
        return [
            'is_recurring.declined' => 'Recurring trips cannot be requested from the app yet. Use the website.',
        ];
    }
}
