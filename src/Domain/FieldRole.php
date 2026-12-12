<?php

declare(strict_types=1);

namespace SfDupeScan\Domain;

enum FieldRole: string
{
    case Id = 'id';
    case FirstName = 'first_name';
    case LastName = 'last_name';
    case FullName = 'full_name';
    case Company = 'company';
    case Email = 'email';
    case Website = 'website';
    case Phone = 'phone';
    case MobilePhone = 'mobile_phone';
    case Street = 'street';
    case City = 'city';
    case State = 'state';
    case PostalCode = 'postal_code';
    case Country = 'country';

    public function label(): string
    {
        return match ($this) {
            self::Id => 'Salesforce Record ID',
            self::FirstName => 'First Name',
            self::LastName => 'Last Name',
            self::FullName => 'Full Name',
            self::Company => 'Company / Account Name',
            self::Email => 'Email',
            self::Website => 'Website',
            self::Phone => 'Phone',
            self::MobilePhone => 'Mobile Phone',
            self::Street => 'Street Address',
            self::City => 'City',
            self::State => 'State / Province',
            self::PostalCode => 'Postal / ZIP Code',
            self::Country => 'Country',
        };
    }
}
