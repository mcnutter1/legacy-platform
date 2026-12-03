<?php

namespace App\Resources;

/**
 * Standard pick-lists for fields that shouldn't be free text (states, countries, colors…). Registry entries attach one
 * with 'options' => [field => list] (strict: the value must be one of the codes) or 'suggest' => [field => list]
 * (a typed value is fine; the list only offers choices). Values are stored as the code; the label is for display.
 */
final class Options
{
    public const US_STATES = [
        'AL' => 'Alabama', 'AK' => 'Alaska', 'AZ' => 'Arizona', 'AR' => 'Arkansas', 'CA' => 'California', 'CO' => 'Colorado', 'CT' => 'Connecticut',
        'DE' => 'Delaware', 'DC' => 'District of Columbia', 'FL' => 'Florida', 'GA' => 'Georgia', 'HI' => 'Hawaii', 'ID' => 'Idaho', 'IL' => 'Illinois',
        'IN' => 'Indiana', 'IA' => 'Iowa', 'KS' => 'Kansas', 'KY' => 'Kentucky', 'LA' => 'Louisiana', 'ME' => 'Maine', 'MD' => 'Maryland',
        'MA' => 'Massachusetts', 'MI' => 'Michigan', 'MN' => 'Minnesota', 'MS' => 'Mississippi', 'MO' => 'Missouri', 'MT' => 'Montana', 'NE' => 'Nebraska',
        'NV' => 'Nevada', 'NH' => 'New Hampshire', 'NJ' => 'New Jersey', 'NM' => 'New Mexico', 'NY' => 'New York', 'NC' => 'North Carolina',
        'ND' => 'North Dakota', 'OH' => 'Ohio', 'OK' => 'Oklahoma', 'OR' => 'Oregon', 'PA' => 'Pennsylvania', 'RI' => 'Rhode Island',
        'SC' => 'South Carolina', 'SD' => 'South Dakota', 'TN' => 'Tennessee', 'TX' => 'Texas', 'UT' => 'Utah', 'VT' => 'Vermont', 'VA' => 'Virginia',
        'WA' => 'Washington', 'WV' => 'West Virginia', 'WI' => 'Wisconsin', 'WY' => 'Wyoming',
        'PR' => 'Puerto Rico', 'VI' => 'U.S. Virgin Islands', 'GU' => 'Guam', 'AS' => 'American Samoa', 'MP' => 'Northern Mariana Islands',
    ];

    public const COUNTRIES = [
        'US' => 'United States', 'CA' => 'Canada', 'MX' => 'Mexico', 'GB' => 'United Kingdom', 'IE' => 'Ireland', 'FR' => 'France', 'DE' => 'Germany', 'IT' => 'Italy',
        'ES' => 'Spain', 'PT' => 'Portugal', 'NL' => 'Netherlands', 'BE' => 'Belgium', 'LU' => 'Luxembourg', 'CH' => 'Switzerland', 'AT' => 'Austria', 'DK' => 'Denmark',
        'SE' => 'Sweden', 'NO' => 'Norway', 'FI' => 'Finland', 'IS' => 'Iceland', 'PL' => 'Poland', 'CZ' => 'Czechia', 'SK' => 'Slovakia', 'HU' => 'Hungary',
        'RO' => 'Romania', 'BG' => 'Bulgaria', 'GR' => 'Greece', 'CY' => 'Cyprus', 'MT' => 'Malta', 'HR' => 'Croatia', 'SI' => 'Slovenia', 'RS' => 'Serbia',
        'BA' => 'Bosnia and Herzegovina', 'ME' => 'Montenegro', 'MK' => 'North Macedonia', 'AL' => 'Albania', 'EE' => 'Estonia', 'LV' => 'Latvia', 'LT' => 'Lithuania',
        'UA' => 'Ukraine', 'MD' => 'Moldova', 'BY' => 'Belarus', 'RU' => 'Russia', 'GE' => 'Georgia', 'AM' => 'Armenia', 'AZ' => 'Azerbaijan', 'TR' => 'Türkiye',
        'IL' => 'Israel', 'PS' => 'Palestine', 'JO' => 'Jordan', 'LB' => 'Lebanon', 'SY' => 'Syria', 'IQ' => 'Iraq', 'IR' => 'Iran', 'SA' => 'Saudi Arabia',
        'AE' => 'United Arab Emirates', 'QA' => 'Qatar', 'BH' => 'Bahrain', 'KW' => 'Kuwait', 'OM' => 'Oman', 'YE' => 'Yemen', 'EG' => 'Egypt', 'LY' => 'Libya',
        'TN' => 'Tunisia', 'DZ' => 'Algeria', 'MA' => 'Morocco', 'SD' => 'Sudan', 'ET' => 'Ethiopia', 'KE' => 'Kenya', 'TZ' => 'Tanzania', 'UG' => 'Uganda',
        'RW' => 'Rwanda', 'NG' => 'Nigeria', 'GH' => 'Ghana', 'SN' => 'Senegal', 'CI' => "Côte d'Ivoire", 'CM' => 'Cameroon', 'ZA' => 'South Africa',
        'NA' => 'Namibia', 'BW' => 'Botswana', 'ZW' => 'Zimbabwe', 'ZM' => 'Zambia', 'MZ' => 'Mozambique', 'MG' => 'Madagascar', 'MU' => 'Mauritius',
        'SC' => 'Seychelles', 'AO' => 'Angola', 'CD' => 'DR Congo', 'IN' => 'India', 'PK' => 'Pakistan', 'BD' => 'Bangladesh', 'LK' => 'Sri Lanka', 'NP' => 'Nepal',
        'MV' => 'Maldives', 'CN' => 'China', 'HK' => 'Hong Kong', 'MO' => 'Macau', 'TW' => 'Taiwan', 'JP' => 'Japan', 'KR' => 'South Korea', 'MN' => 'Mongolia',
        'SG' => 'Singapore', 'MY' => 'Malaysia', 'TH' => 'Thailand', 'VN' => 'Vietnam', 'KH' => 'Cambodia', 'LA' => 'Laos', 'MM' => 'Myanmar', 'PH' => 'Philippines',
        'ID' => 'Indonesia', 'AU' => 'Australia', 'NZ' => 'New Zealand', 'FJ' => 'Fiji', 'PF' => 'French Polynesia', 'KZ' => 'Kazakhstan', 'UZ' => 'Uzbekistan',
        'AF' => 'Afghanistan', 'BR' => 'Brazil', 'AR' => 'Argentina', 'CL' => 'Chile', 'CO' => 'Colombia', 'PE' => 'Peru', 'EC' => 'Ecuador', 'BO' => 'Bolivia',
        'UY' => 'Uruguay', 'PY' => 'Paraguay', 'VE' => 'Venezuela', 'GY' => 'Guyana', 'SR' => 'Suriname', 'PA' => 'Panama', 'CR' => 'Costa Rica', 'NI' => 'Nicaragua',
        'HN' => 'Honduras', 'SV' => 'El Salvador', 'GT' => 'Guatemala', 'BZ' => 'Belize', 'CU' => 'Cuba', 'DO' => 'Dominican Republic', 'HT' => 'Haiti',
        'JM' => 'Jamaica', 'BS' => 'Bahamas', 'BB' => 'Barbados', 'TT' => 'Trinidad and Tobago', 'BM' => 'Bermuda', 'KY' => 'Cayman Islands',
        'VG' => 'British Virgin Islands', 'TC' => 'Turks and Caicos', 'AW' => 'Aruba', 'CW' => 'Curaçao', 'LC' => 'Saint Lucia', 'AG' => 'Antigua and Barbuda',
        'KN' => 'Saint Kitts and Nevis', 'GD' => 'Grenada', 'VC' => 'Saint Vincent and the Grenadines', 'DM' => 'Dominica', 'MC' => 'Monaco', 'LI' => 'Liechtenstein',
        'AD' => 'Andorra', 'SM' => 'San Marino', 'VA' => 'Vatican City', 'GI' => 'Gibraltar', 'JE' => 'Jersey', 'GG' => 'Guernsey', 'IM' => 'Isle of Man',
    ];

    public const COLORS = [
        'black' => 'Black', 'white' => 'White', 'silver' => 'Silver', 'gray' => 'Gray', 'blue' => 'Blue', 'navy' => 'Navy', 'red' => 'Red', 'maroon' => 'Maroon',
        'green' => 'Green', 'brown' => 'Brown', 'tan' => 'Tan', 'beige' => 'Beige', 'gold' => 'Gold', 'champagne' => 'Champagne', 'bronze' => 'Bronze',
        'orange' => 'Orange', 'yellow' => 'Yellow', 'purple' => 'Purple', 'pink' => 'Pink', 'two_tone' => 'Two-tone', 'other' => 'Other',
    ];

    public const CONDITIONS = ['new' => 'New', 'excellent' => 'Excellent', 'very_good' => 'Very good', 'good' => 'Good', 'fair' => 'Fair', 'poor' => 'Poor', 'damaged' => 'Damaged'];

    /** Common issuers of IDs and records (suggestions; any text is accepted). */
    public const ID_AUTHORITIES = [
        'U.S. Department of State' => 'U.S. Department of State', 'U.S. Customs and Border Protection' => 'U.S. Customs and Border Protection',
        'Transportation Security Administration' => 'Transportation Security Administration', 'Social Security Administration' => 'Social Security Administration',
        'U.S. Citizenship and Immigration Services' => 'U.S. Citizenship and Immigration Services', 'Centers for Medicare & Medicaid Services' => 'Centers for Medicare & Medicaid Services',
        'NJ Motor Vehicle Commission' => 'NJ Motor Vehicle Commission', 'NJ Department of Health' => 'NJ Department of Health', 'NJ State Police' => 'NJ State Police',
        'NY Department of Motor Vehicles' => 'NY Department of Motor Vehicles', 'PA Department of Transportation' => 'PA Department of Transportation',
    ];

    /** Loyalty and membership programs people commonly hold (suggestions; any text is accepted). */
    public const PROGRAMS = [
        'United MileagePlus' => 'United MileagePlus', 'American AAdvantage' => 'American AAdvantage', 'Delta SkyMiles' => 'Delta SkyMiles',
        'Southwest Rapid Rewards' => 'Southwest Rapid Rewards', 'JetBlue TrueBlue' => 'JetBlue TrueBlue', 'Alaska Mileage Plan' => 'Alaska Mileage Plan',
        'Air Canada Aeroplan' => 'Air Canada Aeroplan', 'British Airways Executive Club' => 'British Airways Executive Club', 'Air France-KLM Flying Blue' => 'Air France-KLM Flying Blue',
        'Lufthansa Miles & More' => 'Lufthansa Miles & More', 'Emirates Skywards' => 'Emirates Skywards', 'Virgin Atlantic Flying Club' => 'Virgin Atlantic Flying Club',
        'Marriott Bonvoy' => 'Marriott Bonvoy', 'Hilton Honors' => 'Hilton Honors', 'World of Hyatt' => 'World of Hyatt', 'IHG One Rewards' => 'IHG One Rewards',
        'Wyndham Rewards' => 'Wyndham Rewards', 'Accor Live Limitless' => 'Accor Live Limitless', 'National Emerald Club' => 'National Emerald Club',
        'Hertz Gold Plus Rewards' => 'Hertz Gold Plus Rewards', 'Avis Preferred' => 'Avis Preferred', 'Enterprise Plus' => 'Enterprise Plus',
        'Amtrak Guest Rewards' => 'Amtrak Guest Rewards', 'Chase Ultimate Rewards' => 'Chase Ultimate Rewards', 'Amex Membership Rewards' => 'Amex Membership Rewards',
        'Capital One Miles' => 'Capital One Miles', 'Citi ThankYou' => 'Citi ThankYou', 'Priority Pass' => 'Priority Pass', 'CLEAR' => 'CLEAR',
        'Costco' => 'Costco', "Sam's Club" => "Sam's Club", 'Amazon Prime' => 'Amazon Prime', 'AAA' => 'AAA', 'Royal Caribbean Crown & Anchor' => 'Royal Caribbean Crown & Anchor',
        'Disney Vacation Club' => 'Disney Vacation Club',
    ];

    /** Airline alliances (suggestions for a program's alliance). */
    public const ALLIANCES = ['oneworld' => 'oneworld', 'SkyTeam' => 'SkyTeam', 'Star Alliance' => 'Star Alliance'];

    public const LISTS = ['us_states' => self::US_STATES, 'countries' => self::COUNTRIES, 'colors' => self::COLORS, 'conditions' => self::CONDITIONS,
        'id_authorities' => self::ID_AUTHORITIES, 'programs' => self::PROGRAMS, 'alliances' => self::ALLIANCES];

    /** @return list<array{0: string, 1: string}> code/label pairs for the client */
    public static function pairs(string $list): array
    {
        return array_map(fn ($k, $v) => [(string) $k, $v], array_keys(self::LISTS[$list]), self::LISTS[$list]);
    }
}
