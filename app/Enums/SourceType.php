<?php

namespace App\Enums;

enum SourceType: string
{
    use HasOptions;

    case CompanyWebsite = 'company_website';
    case Directory = 'directory';
    case Association = 'association';
    case TradeShow = 'trade_show';
    case Registry = 'registry';
    case Hospitality = 'hospitality_directory';
    case Listing = 'listing';
    case OpenData = 'open_data';
    case UserUrl = 'user_url';
    case Csv = 'csv';
    case Manual = 'manual';
    case Other = 'other';
}
