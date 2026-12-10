<?php

namespace App\Modules\Sellers\Enums;

/** Kinds of verification file a seller can upload. */
enum DocumentType: string
{
    case CommercialRegister = 'commercial_register';
    case IdCard = 'id_card';
    case TaxCertificate = 'tax_certificate';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::CommercialRegister => 'السجل التجاري',
            self::IdCard => 'الهوية الشخصية',
            self::TaxCertificate => 'شهادة ضريبية',
            self::Other => 'وثيقة أخرى',
        };
    }
}
