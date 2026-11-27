<?php

namespace App\Farm\Domain\ValueObjects;

final readonly class CropType
{
    private const VALID_CROPS = [
        // Cereals & grains
        'maize', 'rice', 'sorghum', 'millet', 'wheat', 'barley', 'sesame',

        // Roots & tubers
        'cassava', 'yam', 'sweet_potato', 'irish_potato', 'potato',

        // Legumes & oilseeds
        'beans', 'groundnut', 'groundnuts', 'soybean', 'soybeans', 'cowpea',
        'sunflower', 'cotton',

        // Tree & cash crops
        'cocoa', 'coffee', 'rubber', 'palm_oil', 'palm_kernel', 'cashew',
        'macadamia', 'shea_nut',

        // Fruits
        'banana', 'plantain', 'watermelon', 'papaya', 'pineapple', 'mango',
        'avocado', 'fruits',

        // Vegetables
        'tomato', 'onion', 'pepper', 'cucumber', 'cabbage', 'carrot', 'lettuce',
        'okra', 'eggplant', 'garlic', 'ginger', 'pumpkin', 'vegetables',

        // Other produce traded on the platform
        'honey', 'dried_fish',
    ];

    private function __construct(
        public string $value
    ) {
        if (empty($value)) {
            throw new \InvalidArgumentException('Crop type cannot be empty');
        }
        if (!in_array(strtolower($value), self::VALID_CROPS, true)) {
            throw new \InvalidArgumentException("Invalid crop type: {$value}");
        }
    }

    public static function fromString(string $crop): self
    {
        return new self(strtolower($crop));
    }

    public function toString(): string
    {
        return $this->value;
    }

    public function equals(CropType $other): bool
    {
        return $this->value === $other->value;
    }

    public static function getValidCrops(): array
    {
        return self::VALID_CROPS;
    }
}
