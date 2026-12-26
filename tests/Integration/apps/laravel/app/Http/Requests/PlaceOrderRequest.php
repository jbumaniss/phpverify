<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use PHPVerify\Ensures;

final class PlaceOrderRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['quantity' => ['required', 'integer', 'min:1']];
    }

    #[Ensures('$result >= 1')]
    public function quantity(): int
    {
        return $this->integer('quantity');
    }
}
