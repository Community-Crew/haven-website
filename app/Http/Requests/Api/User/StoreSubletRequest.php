<?php

namespace App\Http\Requests\Api\User;

use App\Http\Requests\Api\BaseApiRequest;

class StoreSubletRequest extends BaseApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            /**
             * First day the subletter lives in the unit.
             *
             * @example 2027-02-01
             */
            'starts_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            /**
             * Last day of the sublet; it ends automatically after this day.
             *
             * @example 2027-07-31
             */
            'ends_on' => ['required', 'date_format:Y-m-d', 'after:starts_on'],
        ];
    }
}
