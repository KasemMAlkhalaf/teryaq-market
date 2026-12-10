<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Models\UserAddress;
use App\Shared\Exceptions\DomainException;
use App\Shared\Http\ApiResponse;
use App\Shared\Support\SyrianPhone;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** /me/addresses: the customer's address book. The first one becomes the default. */
class AddressController
{
    public const MAX = 10;

    public function index(Request $request): JsonResponse
    {
        return ApiResponse::ok($request->user()->hasMany(UserAddress::class)->orderByDesc('is_default')->orderByDesc('id')->get()->map($this->present(...)));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, true);
        $user = $request->user();
        if (UserAddress::where('user_id', $user->id)->count() >= self::MAX) {
            throw new DomainException('too_many_addresses', 'الحد الأقصى '.self::MAX.' عناوين.', 422);
        }

        $address = DB::transaction(function () use ($user, $data) {
            $address = new UserAddress($data);
            $address->user()->associate($user);
            $first = ! UserAddress::where('user_id', $user->id)->exists();
            if (($data['is_default'] ?? false) || $first) {
                UserAddress::where('user_id', $user->id)->update(['is_default' => false]);
                $address->is_default = true;
            }
            $address->save();

            return $address;
        });

        return ApiResponse::created($this->present($address));
    }

    public function update(Request $request, UserAddress $address): JsonResponse
    {
        $this->own($request, $address);
        $data = $this->validated($request, false);

        DB::transaction(function () use ($address, $data) {
            $address->fill($data);
            if (($data['is_default'] ?? false) && ! $address->is_default) {
                UserAddress::where('user_id', $address->user_id)->update(['is_default' => false]);
                $address->is_default = true;
            }
            $address->save();
        });

        return ApiResponse::ok($this->present($address->refresh()));
    }

    public function destroy(Request $request, UserAddress $address): JsonResponse
    {
        $this->own($request, $address);
        DB::transaction(function () use ($address) {
            $address->delete();
            // Keep a default while any address is left.
            if ($address->is_default) {
                UserAddress::where('user_id', $address->user_id)->orderByDesc('id')->first()?->forceFill(['is_default' => true])->save();
            }
        });

        return ApiResponse::noContent();
    }

    private function own(Request $request, UserAddress $address): void
    {
        if ($address->user_id !== $request->user()->id) {
            throw (new ModelNotFoundException)->setModel(UserAddress::class, [$address->id]);
        }
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $create): array
    {
        $text = fn (string $k) => $request->filled($k) ? trim(strip_tags((string) $request->input($k))) : null;
        $request->merge(array_filter([
            'phone' => $request->filled('phone') ? (SyrianPhone::normalize($request->input('phone')) ?? $request->input('phone')) : null,
            ...collect(['label', 'recipient_name', 'city', 'area', 'street', 'building', 'details'])->filter(fn ($k) => $request->has($k))->mapWithKeys(fn ($k) => [$k => $text($k)])->all(),
        ], fn ($v) => $v !== null));

        $required = $create ? 'required' : 'sometimes';

        return $request->validate([
            'label' => ['sometimes', 'nullable', 'string', 'max:40'],
            'recipient_name' => [$required, 'string', 'min:2', 'max:100'],
            'phone' => [$required, 'string', 'regex:'.SyrianPhone::PATTERN],
            'city' => [$required, 'string', 'max:100'],
            'area' => [$required, 'string', 'max:120'],
            'street' => ['sometimes', 'nullable', 'string', 'max:200'],
            'building' => ['sometimes', 'nullable', 'string', 'max:120'],
            'details' => ['sometimes', 'nullable', 'string', 'max:300'],
            'lat' => ['sometimes', 'nullable', 'numeric', 'between:32.0,37.5', 'required_with:lng'],
            'lng' => ['sometimes', 'nullable', 'numeric', 'between:35.5,42.5', 'required_with:lat'],
            'is_default' => ['sometimes', 'boolean'],
        ], [
            'phone.regex' => 'رقم الموبايل السوري غير صحيح (مثال: 0912345678).',
            'lat.between' => 'الموقع يجب أن يكون داخل سوريا.',
        ]);
    }

    /** @return array<string, mixed> */
    private function present(UserAddress $a): array
    {
        return [
            'id' => $a->id,
            ...$a->snapshot(),
            'is_default' => $a->is_default,
            'one_line' => $a->oneLine(),
        ];
    }
}
