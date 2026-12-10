<?php

namespace App\Modules\Payments;

use App\Shared\Exceptions\DomainException;

/** The payment methods the marketplace offers (config market.payment_methods). */
class PaymentProviders
{
    /** @var array<string, class-string<PaymentProvider>> */
    private const KNOWN = [
        'cod' => CashOnDelivery::class,
        'teryaq_pay' => TeryaqPay::class,
    ];

    public function get(string $method): PaymentProvider
    {
        if (! in_array($method, config('market.payment_methods'), true) || ! isset(self::KNOWN[$method])) {
            throw new DomainException('payment_method_unavailable', 'طريقة الدفع هذه غير متاحة.', 422);
        }

        return app(self::KNOWN[$method]);
    }

    /** @return list<array{method: string, label: string}> */
    public function available(): array
    {
        return array_values(array_map(
            fn (string $m) => ['method' => $m, 'label' => $this->get($m)->label()],
            array_filter(config('market.payment_methods'), fn ($m) => isset(self::KNOWN[$m])),
        ));
    }
}
