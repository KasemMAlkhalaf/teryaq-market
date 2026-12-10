<?php

namespace App\Modules\Catalog\Enums;

enum AttributeType: string
{
    case Text = 'text';
    case Number = 'number';
    case Boolean = 'boolean';
    /** One of the attribute's listed options. */
    case Option = 'option';
}
