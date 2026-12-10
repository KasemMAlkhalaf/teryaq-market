<?php

namespace App\Modules\Catalog\Services;

use App\Modules\Catalog\Enums\AttributeType;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductAttribute;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * A product's specifications, given as {"ram": 8, "processor": "..."} by
 * attribute code. Each value is checked against its attribute's type and
 * stored in the matching column, so filters and comparison can use numbers.
 */
class SpecService
{
    /** @return Collection<string, ProductAttribute> attributes that apply to the product, by code */
    public function attributesFor(Product $product): Collection
    {
        return ProductAttribute::forCategory($product->category)->get()->keyBy('code');
    }

    /**
     * Sets the given values; null or "" removes one. With [$prune], values
     * for attributes that no longer apply (after a category change) are dropped.
     *
     * @param  array<string, mixed>  $values
     */
    public function sync(Product $product, array $values, bool $prune = false): void
    {
        $product->loadMissing('category');
        $attributes = $this->attributesFor($product);
        $errors = [];
        $rows = [];

        foreach ($values as $code => $value) {
            $attribute = $attributes->get($code);
            if (! $attribute) {
                $errors["attributes.$code"] = 'هذه المواصفة غير معرّفة لقسم المنتج.';

                continue;
            }
            if ($value === null || $value === '') {
                $rows[$attribute->id] = null;

                continue;
            }
            $stored = $this->cast($attribute, $value);
            if ($stored === null) {
                $errors["attributes.$code"] = $this->message($attribute);

                continue;
            }
            $rows[$attribute->id] = $stored;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        foreach ($rows as $attributeId => $stored) {
            if ($stored === null) {
                $product->attributeValues()->where('product_attribute_id', $attributeId)->delete();
            } else {
                $product->attributeValues()->updateOrCreate(['product_attribute_id' => $attributeId], $stored);
            }
        }

        if ($prune) {
            $product->attributeValues()->whereNotIn('product_attribute_id', $attributes->pluck('id'))->delete();
        }
    }

    /** @return list<ProductAttribute> required attributes the product has no value for */
    public function missingRequired(Product $product): array
    {
        $product->loadMissing('category');
        $have = $product->attributeValues()->pluck('product_attribute_id')->all();

        return $this->attributesFor($product)
            ->filter(fn (ProductAttribute $a) => $a->is_required && ! in_array($a->id, $have, true))
            ->values()
            ->all();
    }

    /** @return array{value_text: ?string, value_number: int|float|null, value_boolean: ?bool}|null null = invalid */
    private function cast(ProductAttribute $attribute, mixed $value): ?array
    {
        $row = ['value_text' => null, 'value_number' => null, 'value_boolean' => null];

        switch ($attribute->type) {
            case AttributeType::Number:
                if (! is_numeric($value) || abs((float) $value) >= 1e12) {
                    return null;
                }
                $row['value_number'] = $value + 0;
                break;
            case AttributeType::Boolean:
                $bool = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($bool === null) {
                    return null;
                }
                $row['value_boolean'] = $bool;
                break;
            case AttributeType::Option:
                if (! is_scalar($value) || ! in_array((string) $value, array_map('strval', $attribute->options ?? []), true)) {
                    return null;
                }
                $row['value_text'] = (string) $value;
                break;
            case AttributeType::Text:
                if (! is_scalar($value)) {
                    return null;
                }
                $text = trim(strip_tags((string) $value));
                if ($text === '' || mb_strlen($text) > 500) {
                    return null;
                }
                $row['value_text'] = $text;
                break;
        }

        return $row;
    }

    private function message(ProductAttribute $attribute): string
    {
        return match ($attribute->type) {
            AttributeType::Number => "«{$attribute->name_ar}» يجب أن يكون رقماً.",
            AttributeType::Boolean => "«{$attribute->name_ar}» يجب أن يكون نعم أو لا.",
            AttributeType::Option => "«{$attribute->name_ar}» يجب أن يكون أحد: ".implode('، ', $attribute->options ?? []),
            AttributeType::Text => "«{$attribute->name_ar}» نص حتى 500 حرف.",
        };
    }
}
