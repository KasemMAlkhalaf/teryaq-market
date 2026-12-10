<?php

namespace Tests\Feature\Orders;

use App\Modules\Identity\Enums\RoleName;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserAddress;
use Illuminate\Support\Str;
use Tests\Feature\Customer\CustomerTestHelpers;

/**
 * Stores in دمشق (A) and حلب (B), a customer in دمشق with an address, and
 * helpers to fill the cart and check out.
 */
trait OrderTestHelpers
{
    use CustomerTestHelpers;

    protected User $customer;

    protected UserAddress $address;

    protected function makeOrderWorld(): void
    {
        $this->makeShop();
        $this->storeB->forceFill(['city' => 'حلب'])->save();
        $this->customer = $this->userWithRole(RoleName::Customer);
        $this->address = new UserAddress([
            'recipient_name' => 'سارة', 'phone' => '+963933123456', 'city' => 'دمشق', 'area' => 'المزة',
        ]);
        $this->address->user()->associate($this->customer);
        $this->address->is_default = true;
        $this->address->save();
    }

    /** @param array<int, int> $lines offer id => quantity */
    protected function fillCart(array $lines): void
    {
        foreach ($lines as $offerId => $qty) {
            $this->postJson('/api/v1/cart/items', ['offer_id' => $offerId, 'quantity' => $qty], $this->asUser($this->customer))->assertCreated();
        }
    }

    protected function checkout(array $extra = [], ?string $key = null)
    {
        return $this->postJson('/api/v1/checkout', [
            'address_id' => $this->address->id,
            'payment_method' => 'cod',
            ...$extra,
        ], [...$this->asUser($this->customer), 'Idempotency-Key' => $key ?? Str::uuid()->toString()]);
    }
}
