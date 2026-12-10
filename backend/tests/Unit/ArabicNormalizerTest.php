<?php

namespace Tests\Unit;

use App\Modules\Search\ArabicNormalizer;
use PHPUnit\Framework\TestCase;

class ArabicNormalizerTest extends TestCase
{
    public function test_people_type_the_same_word_in_many_ways(): void
    {
        $this->assertSame('الكترونيات', ArabicNormalizer::normalize('إلكترونيات'));
        $this->assertSame('الكترونيات', ArabicNormalizer::normalize('الكترونيات'));
        $this->assertSame('ساعه ذكيه', ArabicNormalizer::normalize('ساعة ذكيّة'));
        $this->assertSame('مستشفي', ArabicNormalizer::normalize('مستشفى'));
        $this->assertSame('هاتف', ArabicNormalizer::normalize('هـاتـف'));
        $this->assertSame('هاتف ذكي', ArabicNormalizer::normalize("  هاتِفٌ   ذَكِيّ \n"));
        $this->assertSame('مسوول', ArabicNormalizer::normalize('مسؤول'));
        $this->assertSame('128gb', ArabicNormalizer::normalize('١٢٨GB'));
        $this->assertSame('nova x5', ArabicNormalizer::normalize('Nova X5'));
        $this->assertSame('', ArabicNormalizer::normalize(null));
    }
}
