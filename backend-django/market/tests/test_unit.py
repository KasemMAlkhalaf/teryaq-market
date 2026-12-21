from django.test import SimpleTestCase

from market.shared import phone
from market.shared.slug import slug


class SyrianPhoneTest(SimpleTestCase):
    NUMBERS = {
        "local": ("0933123456", "+963933123456"),
        "no zero": ("933123456", "+963933123456"),
        "e164": ("+963933123456", "+963933123456"),
        "00 prefix": ("00963933123456", "+963933123456"),
        "spaces and dashes": ("0933-123 456", "+963933123456"),
        "arabic digits": ("٠٩٣٣١٢٣٤٥٦", "+963933123456"),
        "landline": ("0112345678", None),
        "too short": ("093312345", None),
        "other country": ("+9613123456", None),
    }

    def test_normalize(self):
        for name, (given, expected) in self.NUMBERS.items():
            with self.subTest(name):
                self.assertEqual(phone.normalize(given), expected)


class SellerStatusTest(SimpleTestCase):
    def test_seller_status_transitions(self):
        from market.sellers import can_become
        self.assertTrue(can_become("pending", "approved"))
        self.assertTrue(can_become("approved", "suspended"))
        self.assertFalse(can_become("pending", "suspended"))
        self.assertFalse(can_become("rejected", "approved"))


class SlugTest(SimpleTestCase):
    def test_slugs_match_laravel(self):
        # Outputs of Laravel's Str::slug on the same inputs.
        cases = {
            "هاتف نوفا": "hatf-nofa",
            "سامسونج غالاكسي S24 ألترا": "samsong-ghalaksy-s24-altra",
            "شاشة 55 إنش — 4K": "shash-55-ansh-4k",
            "Ça va _ déjà @ home": "ca-va-deja-at-home",
            "متجر الأمل للإلكترونيات": "mtgr-alaml-llalktronyat",
            "ثلاجة ذكية ٢٠٢٤": "thlag-thky-2024",
            "عُود مُعَطَّر": "aaod-maatr",
        }
        for given, expected in cases.items():
            self.assertEqual(slug(given), expected)


class ArabicNormalizerTest(SimpleTestCase):
    def test_people_type_the_same_word_in_many_ways(self):
        from market.search import normalize

        self.assertEqual(normalize("إلكترونيات"), "الكترونيات")
        self.assertEqual(normalize("الكترونيات"), "الكترونيات")
        self.assertEqual(normalize("ساعة ذكيّة"), "ساعه ذكيه")
        self.assertEqual(normalize("مستشفى"), "مستشفي")
        self.assertEqual(normalize("هـاتـف"), "هاتف")
        self.assertEqual(normalize("  هاتِفٌ   ذَكِيّ \n"), "هاتف ذكي")
        self.assertEqual(normalize("مسؤول"), "مسوول")
        self.assertEqual(normalize("١٢٨GB"), "128gb")
        self.assertEqual(normalize("Nova X5"), "nova x5")
        self.assertEqual(normalize(None), "")
