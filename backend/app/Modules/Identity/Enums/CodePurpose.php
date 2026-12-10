<?php

namespace App\Modules\Identity\Enums;

/** What a one-time SMS code is for. A code only works for its own purpose. */
enum CodePurpose: string
{
    case PhoneVerification = 'phone_verification';
    case PasswordReset = 'password_reset';

    public function message(string $code, int $minutes): string
    {
        return match ($this) {
            self::PhoneVerification => "رمز تأكيد رقمك في ترياق ماركت: {$code}\nصالح {$minutes} دقائق. لا تشاركه مع أحد.",
            self::PasswordReset => "رمز استعادة كلمة المرور في ترياق ماركت: {$code}\nصالح {$minutes} دقائق. إذا لم تطلبه فتجاهل الرسالة.",
        };
    }
}
