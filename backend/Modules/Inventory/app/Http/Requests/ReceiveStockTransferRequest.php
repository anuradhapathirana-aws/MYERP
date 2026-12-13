<?php

declare(strict_types=1);

namespace Modules\Inventory\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Receive a dispatched transfer. Each line may state what actually arrived (in
 * the stocking UOM); a line left out is received in full. Anything short is
 * transit loss and needs a reason (checked by the service, which knows the
 * dispatched quantities).
 */
class ReceiveStockTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'items'                     => ['nullable', 'array', 'max:500'],
            'items.*.id'                => ['required', 'integer', 'distinct'],
            'items.*.received_quantity' => ['required', 'numeric', 'min:0'],
            'short_reason'              => ['nullable', 'string', 'max:500'],
        ];
    }

    /** @return array<int, float> item id => received quantity */
    public function receivedMap(): array
    {
        $map = [];
        foreach ((array) $this->validated('items', []) as $row) {
            $map[(int) $row['id']] = (float) $row['received_quantity'];
        }

        return $map;
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'items.*.received_quantity' => 'received quantity',
            'short_reason'              => 'reason for the shortage',
        ];
    }
}
