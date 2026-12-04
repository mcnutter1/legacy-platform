<?php

namespace App\Resources;

/**
 * The standard taxonomy of record kinds: for each kind, which attributes it has, what they're called for that kind,
 * which are required, input hints and formats. Forms show only a kind's attributes; the API enforces required fields
 * and formats. Used by Registry entries as `'variants' => Taxonomy::X`.
 */
final class Taxonomy
{
    private const EXPIRY = ['issued_on' => 'Issue date', 'expires_on' => 'Expiration date', 'renew_reminder_days' => 'Start renewing (days before expiry)'];

    private const CERTIFICATE = ['number_last4' => 'Certificate no. (last 4)', 'issuing_authority' => 'Issuing state / county', 'issued_on' => 'Date of event'];

    private const LICENSE = ['number_last4' => 'License no. (last 4)', 'issuing_authority' => 'Issuing agency / state'] + self::EXPIRY;

    private const TRAVELER = ['number_last4' => 'Known Traveler / PASS ID (last 4)', 'issuing_authority' => 'Program', 'issued_on' => 'Approved on',
        'expires_on' => 'Membership expires', 'renew_reminder_days' => 'Start renewing (days before expiry)'];

    public const ASSET_KINDS = ['vehicle', 'boat', 'trailer', 'aircraft', 'jewelry', 'art', 'collectible', 'wine', 'handbag', 'furnishings', 'electronics', 'clothing',
        'sporting_goods', 'tools', 'musical_instrument', 'business_interest', 'private_fund', 'digital_asset', 'intellectual_property', 'receivable', 'other'];

    /** Belongings kept in a home: stored at a property, they count toward its personal property (Coverage C) estimate. */
    public const PERSONAL_PROPERTY_ASSETS = ['jewelry', 'art', 'collectible', 'wine', 'handbag', 'furnishings', 'electronics', 'clothing', 'sporting_goods', 'tools',
        'musical_instrument', 'other'];

    /** Insured on their own policies (auto, boat, aviation): where they are kept is for reference only. */
    public const CONVEYANCE_ASSETS = ['vehicle', 'boat', 'trailer', 'aircraft'];

    private const STORED = ['stored_at_property_id' => 'Stored at', 'location' => 'Where (room, safe, storage unit…)'];

    private const GARAGED = ['stored_at_property_id' => 'Garaged / docked at', 'location' => 'Where (slip, hangar, storage lot…)'];

    public const ASSETS = [
        'field' => 'kind',
        'controls' => ['stored_at_property_id', 'location', 'make', 'model', 'model_year', 'serial_number', 'license_plate', 'registration_number', 'registration_state', 'registration_expires_on',
            'color', 'odometer', 'odometer_as_of', 'engine_hours', 'length_ft', 'materials', 'dimensions', 'condition', 'quantity', 'unfunded_commitment'],
        'kinds' => [
            'vehicle' => ['make' => 'Make', 'model' => 'Model', 'model_year' => 'Year', 'serial_number' => 'VIN', 'license_plate' => 'License plate', 'registration_state' => 'Registration state',
                'registration_expires_on' => 'Registration expires', 'color' => 'Color', 'odometer' => 'Odometer (miles)', 'odometer_as_of' => 'Odometer read on'] + self::GARAGED,
            'boat' => ['make' => 'Manufacturer', 'model' => 'Model', 'model_year' => 'Year', 'serial_number' => 'Hull ID (HIN)', 'registration_number' => 'Registration number',
                'registration_state' => 'Registration state', 'registration_expires_on' => 'Registration expires', 'length_ft' => 'Length (ft)', 'engine_hours' => 'Engine hours', 'color' => 'Hull color'] + self::GARAGED,
            'trailer' => ['make' => 'Make', 'model' => 'Model', 'model_year' => 'Year', 'serial_number' => 'VIN', 'license_plate' => 'License plate', 'registration_state' => 'Registration state',
                'registration_expires_on' => 'Registration expires'] + self::GARAGED,
            'aircraft' => ['make' => 'Manufacturer', 'model' => 'Model', 'model_year' => 'Year', 'serial_number' => 'Serial number', 'registration_number' => 'Tail number',
                'registration_expires_on' => 'Registration expires', 'engine_hours' => 'Airframe hours'] + self::GARAGED,
            'jewelry' => ['make' => 'Designer / brand', 'model' => 'Collection, model & reference', 'model_year' => 'Year made or bought', 'materials' => 'Metal & stones', 'dimensions' => 'Size',
                'serial_number' => 'Certificate / grading report no.', 'condition' => 'Condition'] + self::STORED,
            'art' => ['make' => 'Artist', 'model' => 'Title of work', 'model_year' => 'Year created', 'materials' => 'Medium', 'dimensions' => 'Dimensions',
                'serial_number' => 'Catalogue / inventory no.', 'condition' => 'Condition'] + self::STORED,
            'collectible' => ['make' => 'Maker / issuer', 'model' => 'Item', 'model_year' => 'Year', 'serial_number' => 'Serial / certificate no.', 'condition' => 'Condition / grade', 'quantity' => 'Quantity'] + self::STORED,
            'wine' => ['make' => 'Producer', 'model' => 'Wine', 'model_year' => 'Vintage', 'quantity' => 'Bottles', 'dimensions' => 'Bottle size'] + self::STORED,
            'handbag' => ['make' => 'Designer / brand', 'model' => 'Style', 'model_year' => 'Year', 'materials' => 'Material & color', 'serial_number' => 'Serial / date code', 'condition' => 'Condition'] + self::STORED,
            'furnishings' => ['make' => 'Maker / brand', 'model' => 'Item', 'materials' => 'Materials', 'dimensions' => 'Dimensions', 'condition' => 'Condition', 'quantity' => 'Quantity'] + self::STORED,
            'electronics' => ['make' => 'Brand', 'model' => 'Model', 'model_year' => 'Year', 'serial_number' => 'Serial number', 'condition' => 'Condition', 'quantity' => 'Quantity'] + self::STORED,
            'clothing' => ['make' => 'Designer / brand', 'model' => 'Item', 'materials' => 'Material', 'condition' => 'Condition', 'quantity' => 'Quantity'] + self::STORED,
            'sporting_goods' => ['make' => 'Brand', 'model' => 'Model', 'model_year' => 'Year', 'serial_number' => 'Serial number', 'condition' => 'Condition', 'quantity' => 'Quantity'] + self::STORED,
            'tools' => ['make' => 'Brand', 'model' => 'Model', 'serial_number' => 'Serial number', 'condition' => 'Condition', 'quantity' => 'Quantity'] + self::STORED,
            'musical_instrument' => ['make' => 'Maker', 'model' => 'Model', 'model_year' => 'Year made', 'serial_number' => 'Serial number', 'materials' => 'Materials', 'condition' => 'Condition'] + self::STORED,
            'private_fund' => ['unfunded_commitment' => 'Unfunded commitment'],
            'business_interest' => ['unfunded_commitment' => 'Unfunded commitment'],
            'digital_asset' => ['serial_number' => 'Wallet / identifier'],
            'intellectual_property' => ['serial_number' => 'Registration / patent no.', 'registration_expires_on' => 'Expires'],
            'other' => ['make' => 'Make / maker', 'model' => 'Model', 'model_year' => 'Year', 'serial_number' => 'Serial number', 'condition' => 'Condition'] + self::STORED,
        ],
        'hints' => ['vehicle' => ['serial_number' => '17 characters (no I, O or Q)'], 'trailer' => ['serial_number' => 'Up to 17 characters'], 'boat' => ['serial_number' => '12 characters, e.g. ABC12345D404']],
        'patterns' => [
            'vehicle' => ['serial_number' => ['/^[A-HJ-NPR-Z0-9]{17}$/i', 'A VIN is 17 letters and digits (never I, O or Q).']],
            'trailer' => ['serial_number' => ['/^[A-HJ-NPR-Z0-9]{5,17}$/i', 'A trailer VIN is up to 17 letters and digits (never I, O or Q).']],
        ],
    ];

    /**
     * Vehicle and boat specifics kept in `assets.specs` (beyond the core make/model/year): what a pricing guide asks for.
     * key => [label, type text|select|number|bool, options for select]. `options` (equipment/packages) is a list of names.
     */
    public const ASSET_SPECS = [
        'vehicle' => [
            'trim' => ['Trim', 'text', null],
            'body_style' => ['Body style', 'select', ['Sedan', 'Coupe', 'Hatchback', 'Wagon', 'Convertible', 'SUV', 'Crossover', 'Pickup', 'Minivan', 'Van', 'Golf cart / LSV', 'Other']],
            'drivetrain' => ['Drivetrain', 'select', ['FWD', 'RWD', 'AWD', '4WD']],
            'engine' => ['Engine / motor', 'text', null],
            'transmission' => ['Transmission', 'select', ['Automatic', 'Manual', 'CVT', 'Dual-clutch', 'Single-speed (EV)']],
            'fuel' => ['Fuel', 'select', ['Gasoline', 'Diesel', 'Hybrid', 'Plug-in hybrid', 'Electric', 'Flex fuel']],
            'cab_bed' => ['Cab / bed', 'text', null],
            'battery_kwh' => ['Battery (kWh)', 'number', null],
            'exterior_color' => ['Exterior color', 'text', null],
            'interior' => ['Interior', 'text', null],
            'doors' => ['Doors', 'number', null],
            'seats' => ['Seats', 'number', null],
            'wheels' => ['Wheels', 'text', null],
            'title_status' => ['Title', 'select', ['Clean', 'Rebuilt / salvage', 'Lemon / buyback']],
            'accidents' => ['Accident history', 'select', ['None reported', 'Minor', 'Major']],
            'owners' => ['Previous owners', 'number', null],
        ],
        'boat' => [
            'hull_type' => ['Boat type', 'select', ['Bowrider', 'Center console', 'Deck boat', 'Dual console', 'Jet boat', 'Pontoon', 'Ski / wake', 'Cruiser', 'Express / sport yacht',
                'Bay boat', 'Bass / fishing', 'Walkaround', 'Sailboat', 'Catamaran', 'Personal watercraft', 'Other']],
            'hull_material' => ['Hull material', 'select', ['Fiberglass', 'Aluminum', 'Composite', 'Wood', 'Inflatable / RIB']],
            'beam_ft' => ['Beam (ft)', 'number', null],
            'drive' => ['Propulsion', 'select', ['Outboard', 'Sterndrive', 'Inboard', 'Jet', 'Pod drive', 'Sail']],
            'engine_count' => ['Engines', 'number', null],
            'engine_make' => ['Engine make', 'text', null],
            'engine_model' => ['Engine model', 'text', null],
            'horsepower' => ['Total horsepower', 'number', null],
            'fuel' => ['Fuel', 'select', ['Gasoline', 'Diesel', 'Electric']],
            'trailer_included' => ['Trailer included', 'bool', null],
            'freshwater' => ['Freshwater use only', 'bool', null],
            'storage' => ['Kept', 'select', ['In the water', 'On a lift', 'On a trailer', 'Dry stack', 'Indoor storage']],
        ],
    ];

    public const PERSON_DOCUMENTS = [
        'field' => 'kind',
        'controls' => ['number_last4', 'issuing_authority', 'issued_on', 'expires_on', 'renew_reminder_days'],
        'kinds' => [
            'passport' => ['number_last4' => 'Passport no. (last 4)', 'issuing_authority' => 'Issuing country / authority'] + self::EXPIRY,
            'passport_card' => ['number_last4' => 'Passport card no. (last 4)', 'issuing_authority' => 'Issuing country / authority'] + self::EXPIRY,
            'drivers_license' => ['number_last4' => 'License no. (last 4)', 'issuing_authority' => 'Issuing state'] + self::EXPIRY,
            'state_id' => ['number_last4' => 'ID no. (last 4)', 'issuing_authority' => 'Issuing state'] + self::EXPIRY,
            'real_id' => ['number_last4' => 'ID no. (last 4)', 'issuing_authority' => 'Issuing state'] + self::EXPIRY,
            'birth_certificate' => ['number_last4' => 'Certificate no. (last 4)', 'issuing_authority' => 'Issuing state / county', 'issued_on' => 'Date issued'],
            'social_security_card' => ['number_last4' => 'SSN (last 4)'],
            'global_entry' => self::TRAVELER,
            'tsa_precheck' => self::TRAVELER,
            'nexus' => self::TRAVELER,
            'green_card' => ['number_last4' => 'USCIS no. (last 4)', 'issued_on' => 'Resident since', 'expires_on' => 'Card expires', 'renew_reminder_days' => 'Start renewing (days before expiry)'],
            'visa' => ['number_last4' => 'Visa no. (last 4)', 'issuing_authority' => 'Issuing country'] + self::EXPIRY,
            'naturalization_certificate' => ['number_last4' => 'Certificate no. (last 4)', 'issued_on' => 'Date of naturalization'],
            'marriage_certificate' => ['issued_on' => 'Date of marriage'] + self::CERTIFICATE,
            'divorce_decree' => ['number_last4' => 'Docket no. (last 4)', 'issuing_authority' => 'Court', 'issued_on' => 'Date of decree'],
            'adoption_record' => ['number_last4' => 'Docket no. (last 4)', 'issuing_authority' => 'Court', 'issued_on' => 'Date of adoption'],
            'death_certificate' => ['issued_on' => 'Date of death'] + self::CERTIFICATE,
            'military_id' => ['number_last4' => 'DoD ID (last 4)', 'issuing_authority' => 'Branch'] + self::EXPIRY,
            'dd214' => ['issuing_authority' => 'Branch', 'issued_on' => 'Separation date'],
            'medicare_card' => ['number_last4' => 'Medicare no. (last 4)', 'issued_on' => 'Coverage starts'],
            'health_insurance_card' => ['number_last4' => 'Member ID (last 4)', 'issuing_authority' => 'Insurer', 'issued_on' => 'Coverage starts', 'expires_on' => 'Coverage ends'],
            'vaccination_record' => ['issuing_authority' => 'Provider', 'issued_on' => 'Date given'],
            'professional_license' => self::LICENSE,
            'firearm_license' => ['number_last4' => 'Permit / FID no. (last 4)', 'issuing_authority' => 'Issuing state'] + self::EXPIRY,
            'hunting_fishing_license' => self::LICENSE,
            'boating_license' => ['number_last4' => 'Certificate no. (last 4)', 'issuing_authority' => 'Issuing state', 'issued_on' => 'Date issued'],
            'school_id' => ['issuing_authority' => 'School', 'issued_on' => 'Issue date', 'expires_on' => 'Valid through'],
            'other' => ['number_last4' => 'Number (last 4)', 'issuing_authority' => 'Issued by'] + self::EXPIRY,
        ],
        'required' => [
            'passport' => ['expires_on'], 'passport_card' => ['expires_on'], 'drivers_license' => ['expires_on'], 'state_id' => ['expires_on'], 'real_id' => ['expires_on'],
            'global_entry' => ['expires_on'], 'tsa_precheck' => ['expires_on'], 'nexus' => ['expires_on'], 'green_card' => ['expires_on'], 'visa' => ['expires_on'],
        ],
        'hints' => [
            'passport' => ['renew_reminder_days' => 'Default 270', 'issuing_authority' => 'U.S. Department of State'],
            'global_entry' => ['issuing_authority' => 'U.S. Customs and Border Protection', 'renew_reminder_days' => 'Default 180'],
            'drivers_license' => ['issuing_authority' => 'e.g. NJ Motor Vehicle Commission', 'renew_reminder_days' => 'Default 60'],
            'social_security_card' => ['number_last4' => 'Only the last 4 digits are kept'],
        ],
        // Kind-specific details kept in the record's `details` (shown and edited with the record, not as columns).
        'details' => [
            'passport' => ['name_on_document' => 'Name as printed', 'place_of_birth' => 'Place of birth (as printed)', 'nationality' => 'Nationality'],
            'passport_card' => ['name_on_document' => 'Name as printed'],
            'drivers_license' => ['name_on_document' => 'Name as printed', 'class' => 'Class', 'endorsements' => 'Endorsements / restrictions', 'real_id' => 'REAL ID compliant'],
            'state_id' => ['name_on_document' => 'Name as printed'], 'real_id' => ['name_on_document' => 'Name as printed'],
            'birth_certificate' => ['name_on_document' => 'Name as recorded', 'place' => 'Place of birth', 'parents' => 'Parents as recorded', 'registered_on' => 'Date registered'],
            'social_security_card' => ['name_on_document' => 'Name as printed'],
            'global_entry' => ['name_on_document' => 'Name as printed'], 'tsa_precheck' => ['name_on_document' => 'Name as printed'], 'nexus' => ['name_on_document' => 'Name as printed'],
            'green_card' => ['category' => 'Category', 'country_of_birth' => 'Country of birth'], 'visa' => ['visa_type' => 'Visa type', 'entries' => 'Entries'],
            'marriage_certificate' => ['spouses' => 'Spouses', 'place' => 'Place of marriage', 'officiant' => 'Officiant', 'license_number' => 'License / registration no.'],
            'divorce_decree' => ['parties' => 'Parties'], 'death_certificate' => ['place' => 'Place of death'],
            'boating_license' => ['course_provider' => 'Course provider'], 'professional_license' => ['profession' => 'Profession'],
            'firearm_license' => ['permit_type' => 'Permit type (FID, handgun purchase, carry)', 'name_on_document' => 'Name as printed', 'address_on_card' => 'Address on the card',
                'issuing_agency' => 'Issuing police department'],
        ],
        // One current record per person; a new one is a renewal of it, keeping the old details as history.
        'single' => ['passport', 'passport_card', 'drivers_license', 'state_id', 'real_id', 'birth_certificate', 'social_security_card', 'global_entry', 'tsa_precheck', 'nexus',
            'green_card', 'medicare_card', 'military_id', 'boating_license'],
        // What each stage of life is expected to have on file.
        'expected' => ['adult' => ['birth_certificate', 'social_security_card', 'passport', 'drivers_license'], 'minor' => ['birth_certificate', 'social_security_card', 'passport'],
            'senior' => ['birth_certificate', 'social_security_card', 'passport', 'drivers_license', 'medicare_card']],
    ];

    private const RENEWAL = ['issued_on' => 'Issued', 'expires_on' => 'Expires', 'renew_reminder_days' => 'Start renewing (days before expiry)'];

    /** Special documents an asset carries (registration, title, appraisal…): their own fields, validity and history. */
    public const ASSET_DOCUMENTS = [
        'field' => 'kind',
        'controls' => ['number', 'issuing_authority', 'issued_on', 'expires_on', 'renew_reminder_days'],
        'kinds' => [
            'registration' => ['number' => 'Plate / registration no.', 'issuing_authority' => 'Issuing state'] + self::RENEWAL,
            'title' => ['number' => 'Title no.', 'issuing_authority' => 'Issuing state', 'issued_on' => 'Issued'],
            'insurance_card' => ['number' => 'Policy no.', 'issuing_authority' => 'Insurer', 'issued_on' => 'Effective', 'expires_on' => 'Expires', 'renew_reminder_days' => 'Remind (days before expiry)'],
            'inspection' => ['number' => 'Certificate / sticker no.', 'issuing_authority' => 'Inspection station', 'issued_on' => 'Inspected on', 'expires_on' => 'Next inspection due',
                'renew_reminder_days' => 'Remind (days before due)'],
            'coast_guard_documentation' => ['number' => 'Official no.', 'issuing_authority' => 'Issued by'] + self::RENEWAL,
            'airworthiness_certificate' => ['number' => 'Certificate no.', 'issuing_authority' => 'Issued by', 'issued_on' => 'Issued'],
            'appraisal' => ['number' => 'Report no.', 'issuing_authority' => 'Appraiser', 'issued_on' => 'Appraised on'],
            'grading_report' => ['number' => 'Report no.', 'issuing_authority' => 'Lab (e.g. GIA)', 'issued_on' => 'Report date'],
            'certificate_of_authenticity' => ['number' => 'Certificate no.', 'issuing_authority' => 'Issued by', 'issued_on' => 'Issued'],
            'warranty' => ['number' => 'Contract no.', 'issuing_authority' => 'Provider', 'issued_on' => 'Starts', 'expires_on' => 'Ends', 'renew_reminder_days' => 'Remind (days before end)'],
            'bill_of_sale' => ['number' => 'Reference no.', 'issuing_authority' => 'Seller', 'issued_on' => 'Purchased on'],
            'lien_release' => ['number' => 'Reference no.', 'issuing_authority' => 'Lender', 'issued_on' => 'Released on'],
            'other' => ['number' => 'Number', 'issuing_authority' => 'Issued by'] + self::RENEWAL,
        ],
        'details' => [
            'registration' => ['registered_owner' => 'Registered owner(s)', 'vehicle_class' => 'Class / type', 'fee' => 'Fee paid'],
            'title' => ['owners' => 'Owner(s) on title', 'lienholder' => 'Lienholder', 'brand' => 'Title brand (clean, salvage…)'],
            'insurance_card' => ['insured' => 'Named insured(s)', 'naic' => 'Insurer NAIC no.', 'agency' => 'Issuing agency', 'claims_phone' => 'Claims phone'],
            'inspection' => ['result' => 'Result', 'odometer' => 'Odometer at inspection'],
            'appraisal' => ['value' => 'Appraised value', 'purpose' => 'Purpose (insurance, estate…)'],
            'grading_report' => ['carat' => 'Carat weight', 'color_grade' => 'Color grade', 'clarity' => 'Clarity', 'cut' => 'Cut'],
            'warranty' => ['coverage' => 'What it covers'], 'bill_of_sale' => ['price' => 'Price'],
        ],
        'options' => ['registration' => ['issuing_authority' => 'us_states'], 'title' => ['issuing_authority' => 'us_states']],
        'required' => ['registration' => ['expires_on'], 'insurance_card' => ['expires_on']],
        'single' => ['registration', 'title', 'insurance_card', 'inspection', 'coast_guard_documentation', 'airworthiness_certificate'],
        // Keyed by the asset's kind.
        'expected' => ['vehicle' => ['title', 'registration', 'insurance_card'], 'trailer' => ['title', 'registration'], 'boat' => ['title', 'registration'],
            'aircraft' => ['registration', 'airworthiness_certificate'], 'jewelry' => ['appraisal'], 'art' => ['appraisal', 'certificate_of_authenticity'], 'collectible' => ['appraisal']],
        // Document field => asset field it keeps current (per asset kind where it differs).
        'flows' => ['registration' => ['expires_on' => 'registration_expires_on', 'issuing_authority' => 'registration_state',
            'number' => ['vehicle' => 'license_plate', 'trailer' => 'license_plate', 'boat' => 'registration_number', 'aircraft' => 'registration_number']]],
    ];

    /** Special documents a property carries (deed, title policy, elevation certificate, rental permit…). */
    public const PROPERTY_DOCUMENTS = [
        'field' => 'kind',
        'controls' => ['number', 'issuing_authority', 'issued_on', 'expires_on', 'renew_reminder_days'],
        'kinds' => [
            'deed' => ['number' => 'Book / page or instrument no.', 'issuing_authority' => 'County recorded in', 'issued_on' => 'Recorded on'],
            'owners_title_policy' => ['number' => 'Policy no.', 'issuing_authority' => 'Title insurer', 'issued_on' => 'Effective'],
            'closing_disclosure' => ['number' => 'File no.', 'issuing_authority' => 'Settlement agent', 'issued_on' => 'Closing date'],
            'survey' => ['number' => 'Job no.', 'issuing_authority' => 'Surveyor', 'issued_on' => 'Survey date'],
            'elevation_certificate' => ['number' => 'Certificate no.', 'issuing_authority' => 'Surveyor / engineer', 'issued_on' => 'Certified on'],
            'certificate_of_occupancy' => ['number' => 'Certificate no.', 'issuing_authority' => 'Municipality', 'issued_on' => 'Issued'],
            'rental_permit' => ['number' => 'Permit / license no.', 'issuing_authority' => 'Municipality'] + self::RENEWAL,
            'building_permit' => ['number' => 'Permit no.', 'issuing_authority' => 'Municipality', 'issued_on' => 'Issued', 'expires_on' => 'Closes / expires'],
            'home_warranty' => ['number' => 'Contract no.', 'issuing_authority' => 'Provider', 'issued_on' => 'Starts', 'expires_on' => 'Ends', 'renew_reminder_days' => 'Remind (days before end)'],
            'hoa_documents' => ['issuing_authority' => 'Association', 'issued_on' => 'Dated'],
            'appraisal' => ['number' => 'Report no.', 'issuing_authority' => 'Appraiser', 'issued_on' => 'Appraised on'],
            'other' => ['number' => 'Number', 'issuing_authority' => 'Issued by'] + self::RENEWAL,
        ],
        'details' => [
            'deed' => ['grantors' => 'Grantor(s)', 'grantees' => 'Grantee(s)', 'consideration' => 'Consideration'],
            'owners_title_policy' => ['amount' => 'Coverage amount'],
            'closing_disclosure' => ['price' => 'Price', 'loan_amount' => 'Loan amount', 'cash_to_close' => 'Cash to close'],
            'elevation_certificate' => ['flood_zone' => 'FEMA flood zone', 'base_flood_elevation' => 'Base flood elevation', 'lowest_floor' => 'Lowest floor elevation'],
            'rental_permit' => ['max_occupancy' => 'Max occupancy', 'min_stay' => 'Minimum stay'],
            'appraisal' => ['value' => 'Appraised value', 'purpose' => 'Purpose'], 'building_permit' => ['work' => 'Work permitted'],
        ],
        'single' => ['owners_title_policy', 'elevation_certificate', 'certificate_of_occupancy', 'rental_permit', 'home_warranty'],
        'expected' => ['primary' => ['deed', 'owners_title_policy', 'closing_disclosure'], 'second_home' => ['deed', 'owners_title_policy', 'closing_disclosure'],
            'rental_str' => ['deed', 'owners_title_policy', 'closing_disclosure', 'rental_permit'], 'rental_ltr' => ['deed', 'owners_title_policy', 'closing_disclosure'],
            'land' => ['deed', 'survey']],
        'flows' => ['elevation_certificate' => ['details.flood_zone' => 'flood_zone']],
    ];

    private const ELITE = ['status_level' => 'Elite status', 'status_rank' => 'Tier rank (0 = base)', 'status_expires_on' => 'Status valid through', 'next_level' => 'Next tier',
        'status_points' => 'Qualifying points / miles this year', 'points_to_next_level' => 'Needed for next tier'];

    private const POINTS = ['balance_as_of' => 'Balance as of', 'currency' => 'Currency', 'point_value_cents' => 'Value per point (cents)', 'expiring_balance' => 'Expiring balance',
        'points_expire_on' => 'Points expire', 'lifetime_points' => 'Lifetime points', 'ytd_points' => 'Earned this year', 'member_since' => 'Member since', 'last_activity_on' => 'Last activity'];

    /** Loyalty, rewards and membership programs on a person (also synced from AwardWallet). */
    public const PERSON_PROGRAMS = [
        'field' => 'kind',
        'controls' => ['status_level', 'status_rank', 'status_expires_on', 'next_level', 'status_points', 'points_to_next_level', 'balance', 'currency', 'balance_as_of',
            'point_value_cents', 'face_value', 'card_last4', 'expiring_balance', 'points_expire_on', 'lifetime_points', 'ytd_points', 'member_since', 'last_activity_on', 'alliance'],
        'kinds' => [
            'airline' => ['balance' => 'Miles', 'points_to_next_level' => 'Needed for next tier', 'alliance' => 'Alliance', 'points_expire_on' => 'Miles expire',
                'expiring_balance' => 'Miles expiring', 'ytd_points' => 'Miles earned this year', 'lifetime_points' => 'Lifetime miles'] + self::ELITE + self::POINTS,
            'hotel' => ['balance' => 'Points', 'status_points' => 'Qualifying nights this year', 'points_to_next_level' => 'Nights needed for next tier'] + self::ELITE + self::POINTS,
            'car_rental' => ['status_level' => 'Status', 'status_rank' => 'Tier rank (0 = base)', 'status_expires_on' => 'Status valid through', 'next_level' => 'Next tier',
                'balance' => 'Points / credits'] + self::POINTS,
            'rail' => ['status_level' => 'Status', 'status_expires_on' => 'Status valid through', 'next_level' => 'Next tier', 'points_to_next_level' => 'Needed for next tier',
                'balance' => 'Points'] + self::POINTS,
            'cruise' => ['status_level' => 'Tier', 'status_rank' => 'Tier rank (0 = base)', 'next_level' => 'Next tier', 'points_to_next_level' => 'Points / nights to next tier',
                'balance' => 'Points / nights'] + self::POINTS,
            'card_rewards' => ['balance' => 'Points'] + self::POINTS,
            'membership' => ['status_level' => 'Membership level', 'status_expires_on' => 'Renews / expires', 'member_since' => 'Member since'],
            'travel_service' => ['status_level' => 'Plan', 'status_expires_on' => 'Renews / expires', 'member_since' => 'Member since'],
            'voucher' => ['status_level' => 'Type', 'face_value' => 'Value ($)', 'balance' => 'Points / nights (if not dollars)', 'currency' => 'Currency',
                'card_last4' => 'Card / certificate no. (last 4)', 'points_expire_on' => 'Expires'],
            'other' => ['status_level' => 'Status', 'status_expires_on' => 'Valid through', 'next_level' => 'Next tier', 'balance' => 'Balance'] + self::POINTS,
        ],
        'hints' => [
            'travel_service' => ['status_level' => 'e.g. Priority Pass Prestige, CLEAR Plus'], 'membership' => ['status_level' => 'e.g. Executive'],
            'airline' => ['point_value_cents' => 'Leave blank to use the published estimate', 'status_points' => 'e.g. MQDs, Tier Points or PQPs'],
            'hotel' => ['point_value_cents' => 'Leave blank to use the published estimate'], 'card_rewards' => ['point_value_cents' => 'Leave blank to use the published estimate'],
            'voucher' => ['status_level' => 'Gift card, travel voucher, certificate, companion ticket…', 'card_last4' => 'Only the last 4 — never the full number or PIN'],
        ],
    ];

    /** A program's default currency by kind. */
    public const PROGRAM_CURRENCY = ['airline' => 'miles', 'hotel' => 'points', 'car_rental' => 'points', 'rail' => 'points', 'cruise' => 'points', 'card_rewards' => 'points',
        'voucher' => 'dollars', 'other' => 'points'];

    /**
     * Estimated value of a point/mile in US cents, used when a program has no value of its own. ESTIMATES, not quotes:
     * The Points Guy, "What are points and miles worth? TPG's December 2026 monthly valuations" (published 2026-12-01,
     * https://thepointsguy.com/loyalty-programs/monthly-valuations). Matched on the AwardWallet provider code (best effort)
     * or a pattern on the program name; refresh monthly-ish and note the date above.
     *
     * @var array<string, array{cents: string, codes: list<string>, pattern: string, alliance?: string}>
     */
    public const POINT_VALUES = [
        'amex_mr' => ['cents' => '2.0', 'codes' => ['amex', 'americanexpress'], 'pattern' => '/membership rewards|american express|\\bamex\\b/i'],
        'capital_one' => ['cents' => '1.85', 'codes' => ['capitalcards', 'capitalone'], 'pattern' => '/capital one/i'],
        'chase_ur' => ['cents' => '2.1', 'codes' => ['chase'], 'pattern' => '/ultimate rewards|\\bchase\\b/i'],
        'citi_ty' => ['cents' => '1.95', 'codes' => ['citybank', 'citi'], 'pattern' => '/thankyou|\\bciti\\b/i'],
        'wells_fargo' => ['cents' => '1.8', 'codes' => ['wellsfargo'], 'pattern' => '/wells fargo/i'],
        'us_bank' => ['cents' => '1.6', 'codes' => ['usbank'], 'pattern' => '/u\\.?s\\.? bank/i'],
        'bilt' => ['cents' => '2.2', 'codes' => ['bilt'], 'pattern' => '/\\bbilt\\b/i'],
        'rove' => ['cents' => '2.05', 'codes' => ['rove'], 'pattern' => '/\\brove\\b/i'],
        'aeromexico' => ['cents' => '0.8', 'codes' => ['aeromexico'], 'pattern' => '/aerom.{1,2}xico/i', 'alliance' => 'SkyTeam'],
        'aeroplan' => ['cents' => '1.4', 'codes' => ['aeroplan', 'aircanada'], 'pattern' => '/aeroplan|air canada/i', 'alliance' => 'Star Alliance'],
        'alaska' => ['cents' => '1.6', 'codes' => ['alaskaair'], 'pattern' => '/alaska|atmos|mileage plan/i', 'alliance' => 'oneworld'],
        'american' => ['cents' => '1.45', 'codes' => ['aa'], 'pattern' => '/aadvantage|american airlines/i', 'alliance' => 'oneworld'],
        'ana' => ['cents' => '1.3', 'codes' => ['ana'], 'pattern' => '/\\bana\\b|all nippon/i', 'alliance' => 'Star Alliance'],
        'avianca' => ['cents' => '1.65', 'codes' => ['taca', 'avianca'], 'pattern' => '/lifemiles|avianca/i', 'alliance' => 'Star Alliance'],
        'avios' => ['cents' => '1.35', 'codes' => ['british', 'iberia', 'aerlingus', 'qatar'], 'pattern' => '/avios|british airways|executive club|iberia|aer lingus|qatar/i', 'alliance' => 'oneworld'],
        'asia_miles' => ['cents' => '1.3', 'codes' => ['asia', 'cathay'], 'pattern' => '/asia miles|cathay/i', 'alliance' => 'oneworld'],
        'delta' => ['cents' => '1.2', 'codes' => ['delta'], 'pattern' => '/delta|skymiles/i', 'alliance' => 'SkyTeam'],
        'emirates' => ['cents' => '1.0', 'codes' => ['skywards', 'emirates'], 'pattern' => '/emirates|skywards/i'],
        'etihad' => ['cents' => '1.1', 'codes' => ['etihad'], 'pattern' => '/etihad/i'],
        'flying_blue' => ['cents' => '1.45', 'codes' => ['airfrance', 'klm'], 'pattern' => '/flying blue|air france|\\bklm\\b/i', 'alliance' => 'SkyTeam'],
        'frontier' => ['cents' => '1.3', 'codes' => ['frontierairlines', 'frontier'], 'pattern' => '/frontier/i'],
        'jetblue' => ['cents' => '1.35', 'codes' => ['jetblue'], 'pattern' => '/jetblue|trueblue/i'],
        'qantas' => ['cents' => '1.25', 'codes' => ['qantas'], 'pattern' => '/qantas/i', 'alliance' => 'oneworld'],
        'krisflyer' => ['cents' => '1.25', 'codes' => ['singaporeair', 'krisflyer'], 'pattern' => '/krisflyer|singapore airlines/i', 'alliance' => 'Star Alliance'],
        'southwest' => ['cents' => '1.25', 'codes' => ['rapidrewards', 'southwest'], 'pattern' => '/southwest|rapid rewards/i'],
        'turkish' => ['cents' => '1.1', 'codes' => ['turkish'], 'pattern' => '/turkish|miles&smiles|miles & smiles/i', 'alliance' => 'Star Alliance'],
        'united' => ['cents' => '1.2', 'codes' => ['mileageplus', 'united'], 'pattern' => '/united|mileageplus/i', 'alliance' => 'Star Alliance'],
        'virgin_atlantic' => ['cents' => '1.5', 'codes' => ['virgin'], 'pattern' => '/virgin atlantic|flying club/i', 'alliance' => 'SkyTeam'],
        'accor' => ['cents' => '2.2', 'codes' => ['accorhotels', 'accor'], 'pattern' => '/accor|live limitless/i'],
        'best_western' => ['cents' => '0.6', 'codes' => ['bestwestern'], 'pattern' => '/best western/i'],
        'choice' => ['cents' => '0.8', 'codes' => ['choice', 'choicehotels'], 'pattern' => '/choice privileges|choice hotels/i'],
        'hilton' => ['cents' => '0.4', 'codes' => ['hhonors', 'hilton'], 'pattern' => '/hilton/i'],
        'ihg' => ['cents' => '0.55', 'codes' => ['ichotelsgroup', 'ihg'], 'pattern' => '/\\bihg\\b|intercontinental/i'],
        'marriott' => ['cents' => '0.7', 'codes' => ['marriott', 'marriottbonvoy'], 'pattern' => '/marriott|bonvoy/i'],
        'hyatt' => ['cents' => '1.65', 'codes' => ['goldpassport', 'hyatt'], 'pattern' => '/hyatt/i'],
        'wyndham' => ['cents' => '0.55', 'codes' => ['triprewards', 'wyndham'], 'pattern' => '/wyndham/i'],
    ];

    public const POINT_VALUES_SOURCE = 'The Points Guy monthly valuations, December 2026 (estimates)';

    /** The published valuation entry for a program, by provider code first, then by name. */
    public static function pointValue(?string $providerCode, ?string $program): ?array
    {
        $code = strtolower(trim((string) $providerCode));
        if ($code !== '') {
            foreach (self::POINT_VALUES as $key => $v) {
                if (in_array($code, $v['codes'], true)) {
                    return ['key' => $key] + $v;
                }
            }
        }
        $name = trim((string) $program);
        if ($name !== '') {
            foreach (self::POINT_VALUES as $key => $v) {
                if (preg_match($v['pattern'], $name)) {
                    return ['key' => $key] + $v;
                }
            }
        }

        return null;
    }

    public const ESTATE_DOCUMENTS = [
        'field' => 'kind',
        'controls' => ['entity_id', 'executed_on', 'review_due_on', 'original_location', 'witness_status', 'notary_status', 'attorney_contact_id', 'supersedes_id'],
        'kinds' => [
            'will' => ['executed_on' => 'Signed on', 'witness_status' => 'Witnesses', 'notary_status' => 'Self-proving affidavit (notary)', 'attorney_contact_id' => 'Drafting attorney',
                'original_location' => 'Where the signed original is', 'review_due_on' => 'Next review', 'supersedes_id' => 'Replaces'],
            'codicil' => ['executed_on' => 'Signed on', 'witness_status' => 'Witnesses', 'notary_status' => 'Notary', 'attorney_contact_id' => 'Drafting attorney',
                'original_location' => 'Where the signed original is', 'supersedes_id' => 'Amends'],
            'revocable_trust' => ['entity_id' => 'Trust', 'executed_on' => 'Signed on', 'notary_status' => 'Notary', 'attorney_contact_id' => 'Drafting attorney',
                'original_location' => 'Where the signed original is', 'review_due_on' => 'Next review', 'supersedes_id' => 'Restates'],
            'irrevocable_trust' => ['entity_id' => 'Trust', 'executed_on' => 'Signed on', 'notary_status' => 'Notary', 'attorney_contact_id' => 'Drafting attorney',
                'original_location' => 'Where the signed original is', 'review_due_on' => 'Next review'],
            'trust_amendment' => ['entity_id' => 'Trust', 'executed_on' => 'Signed on', 'notary_status' => 'Notary', 'attorney_contact_id' => 'Drafting attorney',
                'original_location' => 'Where the signed original is', 'supersedes_id' => 'Amends'],
            'poa_financial' => ['executed_on' => 'Signed on', 'notary_status' => 'Notary', 'witness_status' => 'Witnesses', 'attorney_contact_id' => 'Drafting attorney',
                'original_location' => 'Where the signed original is', 'review_due_on' => 'Next review', 'supersedes_id' => 'Replaces'],
            'healthcare_directive' => ['executed_on' => 'Signed on', 'witness_status' => 'Witnesses', 'notary_status' => 'Notary', 'original_location' => 'Where the signed original is',
                'review_due_on' => 'Next review', 'supersedes_id' => 'Replaces'],
            'healthcare_proxy' => ['executed_on' => 'Signed on', 'witness_status' => 'Witnesses', 'notary_status' => 'Notary', 'original_location' => 'Where the signed original is',
                'review_due_on' => 'Next review', 'supersedes_id' => 'Replaces'],
            'guardianship' => ['executed_on' => 'Signed on', 'witness_status' => 'Witnesses', 'notary_status' => 'Notary', 'attorney_contact_id' => 'Drafting attorney',
                'original_location' => 'Where the signed original is', 'review_due_on' => 'Next review'],
            'letter_of_instruction' => ['executed_on' => 'Written on', 'original_location' => 'Where it is kept', 'review_due_on' => 'Next review', 'supersedes_id' => 'Replaces'],
            'prenup' => ['executed_on' => 'Signed on', 'notary_status' => 'Notary', 'attorney_contact_id' => 'Attorney', 'original_location' => 'Where the signed original is'],
            'postnup' => ['executed_on' => 'Signed on', 'notary_status' => 'Notary', 'attorney_contact_id' => 'Attorney', 'original_location' => 'Where the signed original is'],
            'buy_sell' => ['entity_id' => 'Business', 'executed_on' => 'Signed on', 'attorney_contact_id' => 'Attorney', 'original_location' => 'Where the signed original is',
                'review_due_on' => 'Next review (valuation formula)'],
            'other' => ['entity_id' => 'Entity', 'executed_on' => 'Signed on', 'witness_status' => 'Witnesses', 'notary_status' => 'Notary', 'attorney_contact_id' => 'Attorney',
                'original_location' => 'Where the original is', 'review_due_on' => 'Next review', 'supersedes_id' => 'Replaces'],
        ],
        'hints' => ['will' => ['original_location' => 'e.g. attorney\'s vault, home safe'], 'revocable_trust' => ['original_location' => 'e.g. attorney\'s vault, home safe']],
    ];

    private const ORIGINAL = ['original_location' => 'Where the original is kept'];

    private const TAX = ['tax_year' => 'Tax year'];

    public const VAULT_DOCUMENTS = [
        'field' => 'doc_type',
        'controls' => ['tax_year', 'original_location'],
        'kinds' => [
            'paystub' => self::TAX, 'w2' => self::TAX, '1099' => self::TAX, 'k1' => self::TAX, 'tax_return' => self::TAX, 'tax_form' => self::TAX,
            'receipt' => self::TAX, 'statement' => self::TAX, 'invoice' => self::TAX,
            'deed' => self::ORIGINAL, 'title' => self::ORIGINAL, 'will' => self::ORIGINAL, 'trust' => self::ORIGINAL, 'poa' => self::ORIGINAL, 'directive' => self::ORIGINAL,
            'id' => self::ORIGINAL, 'contract' => self::ORIGINAL, 'appraisal' => self::ORIGINAL, 'policy' => self::ORIGINAL, 'warranty' => self::ORIGINAL,
            'registration' => self::ORIGINAL, 'certificate' => self::ORIGINAL, 'license' => self::ORIGINAL, 'permit' => self::ORIGINAL, 'survey' => self::ORIGINAL,
            'inspection' => [], 'manual' => [],
            'declarations' => [], 'insurance_card' => [], 'photo' => [], 'import_file' => [], 'report' => [], 'correspondence' => [], 'other' => self::TAX + self::ORIGINAL,
        ],
        'required' => ['w2' => ['tax_year'], '1099' => ['tax_year'], 'k1' => ['tax_year'], 'tax_return' => ['tax_year']],
    ];

    /** Groups of home systems, in display order. */
    public const HOME_SYSTEM_CATEGORIES = [
        'hvac' => 'Heating & cooling', 'plumbing' => 'Water & plumbing', 'electrical' => 'Electrical & power', 'kitchen' => 'Kitchen appliances', 'laundry' => 'Laundry',
        'exterior' => 'Roof & exterior', 'interior' => 'Interior finishes', 'outdoor' => 'Pool & outdoor', 'safety' => 'Safety & security', 'technology' => 'Smart home & tech',
        'other' => 'Other',
    ];

    /** Which homeowners coverage a system normally falls under: A dwelling (built in), B other structures (detached), C personal property (freestanding). */
    /** Appliances sold both built-in and freestanding: their installation decides Coverage A (built in) or C (freestanding). */
    public const HOME_SYSTEM_INSTALLABLE = ['refrigerator', 'freezer', 'wine_refrigerator', 'beverage_center', 'ice_maker', 'range', 'microwave', 'washer', 'dryer'];

    public const INSTALLATION_CLASS = ['built_in' => 'dwelling', 'freestanding' => 'personal_property'];

    public const COVERAGE_CLASSES = ['dwelling' => 'Dwelling (Coverage A)', 'other_structures' => 'Other structures (Coverage B)', 'personal_property' => 'Personal property (Coverage C)'];

    /** Year the replacement-cost bands are priced in; estimates are indexed forward from it. */
    public const HOME_SYSTEM_PRICE_YEAR = 2025;

    /**
     * Mechanical systems, appliances and fixtures a home has. Per kind:
     * [category, typical life low, high (years), service interval (months) or null, routine service, coverage class,
     *  installed replacement cost [standard, premium, luxury] in HOME_SYSTEM_PRICE_YEAR dollars or null, capacity label or null, has a fuel].
     * Lifespans follow the InterNACHI / NAHB life-expectancy tables; costs are national rule-of-thumb installed prices,
     * not quotes (docs/HOME_SYSTEMS.md). A record's own expected life, interval, class and replacement cost override these.
     */
    private const HOME_SYSTEM_CATALOG = [
        'furnace' => ['hvac', 15, 20, 12, 'Annual tune-up: burner, heat exchanger, flue and filter', 'dwelling', [4500, 7500, 12000], 'Output (BTU/h)', true],
        'boiler' => ['hvac', 20, 30, 12, 'Annual service: burner, controls, relief valve and venting', 'dwelling', [7000, 11000, 16000], 'Output (BTU/h)', true],
        'heat_pump' => ['hvac', 12, 15, 12, 'Annual service: coils, refrigerant charge, defrost and filter', 'dwelling', [7000, 11000, 16000], 'Capacity (tons)', false],
        'central_ac' => ['hvac', 12, 15, 12, 'Spring service: clean condenser coil, check refrigerant and drain', 'dwelling', [5500, 8500, 12000], 'Capacity (tons)', false],
        'air_handler' => ['hvac', 15, 20, 12, 'Replace the filter; inspect blower, coil and condensate drain', 'dwelling', [2500, 4000, 6000], 'Capacity (tons)', false],
        'ductless_mini_split' => ['hvac', 12, 15, 12, 'Clean filters and heads; annual service', 'dwelling', [4000, 6000, 9000], 'Capacity (BTU/h)', false],
        'humidifier' => ['hvac', 8, 12, 12, 'Replace the water panel before each heating season', 'dwelling', [600, 900, 1400], null, false],
        'dehumidifier' => ['hvac', 5, 8, 12, 'Clean the filter and check the drain', 'personal_property', [300, 1800, 2800], 'Capacity (pints/day)', false],
        'erv_hrv' => ['hvac', 15, 20, 12, 'Clean filters and core', 'dwelling', [2500, 4000, 6000], null, false],
        'ductwork' => ['hvac', 25, 35, null, null, 'dwelling', [6000, 10000, 15000], null, false],
        'thermostat' => ['hvac', 10, 15, null, null, 'dwelling', [250, 450, 700], null, false],
        'water_heater_tank' => ['plumbing', 8, 12, 12, 'Flush the tank and test the relief valve; check the anode every 3 years', 'dwelling', [1800, 3000, 4500], 'Tank size (gal)', true],
        'water_heater_tankless' => ['plumbing', 15, 20, 12, 'Descale the heat exchanger and clean the inlet filter', 'dwelling', [3500, 5000, 7000], 'Max flow (GPM)', true],
        'water_softener' => ['plumbing', 10, 15, 12, 'Clean the brine tank; keep salt topped up', 'dwelling', [1500, 2500, 4000], 'Capacity (grains)', false],
        'water_filtration' => ['plumbing', 10, 15, 12, 'Replace filters / cartridges and UV lamp', 'dwelling', [1000, 2500, 5000], null, false],
        'well_pump' => ['plumbing', 10, 15, null, null, 'dwelling', [1500, 2500, 4000], 'Horsepower', false],
        'sump_pump' => ['plumbing', 7, 10, 12, 'Test the pump and battery backup each spring', 'dwelling', [600, 1200, 2500], null, false],
        'sewage_ejector' => ['plumbing', 7, 10, 12, 'Inspect the pump, float and check valve', 'dwelling', [1500, 2500, 3500], null, false],
        'septic_system' => ['plumbing', 20, 40, 36, 'Pump and inspect the tank', 'dwelling', [8000, 15000, 25000], 'Tank size (gal)', false],
        'plumbing_fixtures' => ['plumbing', 15, 25, null, null, 'dwelling', [3000, 8000, 20000], null, false],
        'electrical_panel' => ['electrical', 25, 40, null, null, 'dwelling', [2000, 3500, 5000], 'Service (amps)', false],
        'generator' => ['electrical', 20, 30, 12, 'Annual service: oil, filters, plugs and battery; confirm the weekly self-test', 'dwelling', [9000, 13000, 20000], 'Output (kW)', true],
        'solar_pv' => ['electrical', 25, 30, 12, 'Check production and inverter alerts; inspect panels and mounts', 'dwelling', [30000, 45000, 65000], 'System size (kW DC)', false],
        'solar_inverter' => ['electrical', 10, 15, null, null, 'dwelling', [2000, 3500, 5000], 'Capacity (kW)', false],
        'battery_storage' => ['electrical', 10, 15, null, null, 'dwelling', [12000, 15000, 25000], 'Capacity (kWh)', false],
        'ev_charger' => ['electrical', 10, 15, null, null, 'dwelling', [1200, 2000, 3000], 'Circuit (amps)', false],
        'refrigerator' => ['kitchen', 10, 15, 6, 'Clean condenser coils; replace the water filter', 'personal_property', [1800, 4500, 14000], 'Capacity (cu ft)', false],
        'freezer' => ['kitchen', 12, 16, null, null, 'personal_property', [800, 1500, 4000], 'Capacity (cu ft)', false],
        'wine_refrigerator' => ['kitchen', 10, 12, null, null, 'personal_property', [1000, 3000, 7000], 'Bottles', false],
        'beverage_center' => ['kitchen', 10, 12, null, null, 'personal_property', [800, 2000, 4500], null, false],
        'ice_maker' => ['kitchen', 8, 10, 6, 'Clean and descale', 'personal_property', [1500, 3000, 5000], null, false],
        'range' => ['kitchen', 13, 15, null, null, 'personal_property', [1200, 4000, 12000], 'Width (in)', true],
        'wall_oven' => ['kitchen', 13, 15, null, null, 'dwelling', [2000, 4500, 9000], 'Configuration', true],
        'cooktop' => ['kitchen', 13, 15, null, null, 'dwelling', [1000, 2500, 6000], 'Width (in)', true],
        'range_hood' => ['kitchen', 14, 20, 3, 'Clean the grease filters', 'dwelling', [500, 1500, 4000], 'Airflow (CFM)', false],
        'microwave' => ['kitchen', 9, 10, null, null, 'personal_property', [300, 900, 2500], null, false],
        'dishwasher' => ['kitchen', 9, 12, 3, 'Clean the filter and spray arms', 'dwelling', [900, 1500, 2500], null, false],
        'garbage_disposal' => ['kitchen', 10, 12, null, null, 'dwelling', [300, 500, 800], 'Horsepower', false],
        'trash_compactor' => ['kitchen', 10, 12, null, null, 'personal_property', [900, 1500, 2200], null, false],
        'warming_drawer' => ['kitchen', 15, 20, null, null, 'dwelling', [1200, 2000, 3000], null, false],
        'washer' => ['laundry', 10, 13, 12, 'Clean the drum and gasket; replace supply hoses every 5 years', 'personal_property', [900, 1500, 2500], null, false],
        'dryer' => ['laundry', 12, 14, 12, 'Clean the dryer vent duct (fire risk)', 'personal_property', [900, 1500, 2500], null, true],
        'roof' => ['exterior', 20, 30, 12, 'Inspect after winter: shingles, flashing, vents', 'dwelling', [15000, 25000, 45000], 'Material', false],
        'siding' => ['exterior', 25, 40, null, null, 'dwelling', [15000, 30000, 55000], 'Material', false],
        'windows' => ['exterior', 20, 30, null, null, 'dwelling', [15000, 30000, 60000], 'Count', false],
        'exterior_doors' => ['exterior', 25, 40, null, null, 'dwelling', [2000, 5000, 12000], 'Count', false],
        'garage_door' => ['exterior', 20, 30, 12, 'Lubricate, balance and check the springs', 'dwelling', [1500, 3000, 6000], 'Count', false],
        'garage_door_opener' => ['exterior', 10, 15, 12, 'Test the auto-reverse and photo eyes', 'dwelling', [500, 800, 1200], null, false],
        'gutters' => ['exterior', 20, 30, 6, 'Clean gutters and downspouts', 'dwelling', [2000, 4000, 8000], null, false],
        'chimney' => ['exterior', 50, 100, 12, 'Sweep and inspect (Level 1)', 'dwelling', [3000, 6000, 12000], null, false],
        'deck' => ['exterior', 20, 30, 24, 'Clean and seal; check fasteners and ledger', 'dwelling', [15000, 30000, 60000], 'Area (sq ft)', false],
        'fireplace' => ['interior', 30, 50, 12, 'Clean and inspect the firebox; service gas logs and pilot', 'dwelling', [3000, 6000, 12000], null, true],
        'hardwood_floors' => ['interior', 30, 50, 120, 'Screen and recoat or refinish', 'dwelling', [15000, 30000, 60000], 'Area (sq ft)', false],
        'carpet' => ['interior', 8, 12, null, null, 'dwelling', [3000, 6000, 12000], 'Area (sq ft)', false],
        'tile_flooring' => ['interior', 40, 60, null, null, 'dwelling', [6000, 12000, 25000], 'Area (sq ft)', false],
        'cabinetry' => ['interior', 25, 50, null, null, 'dwelling', [15000, 35000, 75000], null, false],
        'countertops' => ['interior', 25, 50, null, null, 'dwelling', [4000, 9000, 20000], 'Material', false],
        'built_ins' => ['interior', 30, 50, null, null, 'dwelling', [5000, 15000, 40000], null, false],
        'wine_cellar_cooling' => ['interior', 10, 15, 12, 'Clean the coils and check the drain', 'dwelling', [3000, 6000, 10000], 'Capacity (BTU/h)', false],
        'pool' => ['outdoor', 20, 30, 12, 'Open and close; inspect the shell, coping and equipment', 'other_structures', [50000, 85000, 130000], 'Volume (gal)', false],
        'pool_liner' => ['outdoor', 8, 12, null, null, 'other_structures', [4000, 6000, 9000], null, false],
        'pool_heater' => ['outdoor', 8, 12, 12, 'Annual service before opening', 'other_structures', [3500, 5000, 7000], 'Output (BTU/h)', true],
        'pool_pump' => ['outdoor', 8, 12, null, null, 'other_structures', [1200, 2000, 3000], 'Horsepower', false],
        'pool_filter' => ['outdoor', 10, 15, 12, 'Clean or replace the filter media', 'other_structures', [800, 1500, 2500], null, false],
        'pool_cover' => ['outdoor', 7, 10, null, null, 'other_structures', [2500, 6000, 15000], null, false],
        'hot_tub' => ['outdoor', 10, 15, 3, 'Drain, clean and refill; replace the filter', 'other_structures', [6000, 10000, 18000], 'Seats', true],
        'irrigation' => ['outdoor', 20, 25, 12, 'Spring start-up and fall blowout', 'other_structures', [3000, 5000, 8000], 'Zones', false],
        'outdoor_kitchen' => ['outdoor', 15, 20, 12, 'Clean and cover; service the grill burners', 'other_structures', [10000, 25000, 50000], null, true],
        'grill' => ['outdoor', 10, 15, null, null, 'personal_property', [1500, 4000, 8000], null, true],
        'fence' => ['outdoor', 15, 30, null, null, 'other_structures', [5000, 12000, 25000], 'Length (ft)', false],
        'pergola' => ['outdoor', 10, 20, null, null, 'other_structures', [2500, 6000, 15000], 'Size', false],
        'shed' => ['outdoor', 20, 30, null, null, 'other_structures', [3000, 8000, 15000], null, false],
        'patio' => ['outdoor', 25, 50, null, null, 'other_structures', [10000, 25000, 60000], 'Area (sq ft)', false],
        'driveway' => ['outdoor', 20, 30, 36, 'Sealcoat (asphalt); fill cracks', 'other_structures', [5000, 10000, 20000], 'Material', false],
        'outdoor_lighting' => ['outdoor', 15, 20, null, null, 'other_structures', [2000, 5000, 10000], null, false],
        'smoke_detectors' => ['safety', 10, 10, 12, 'Test each unit; replace batteries; replace units at 10 years', 'dwelling', [400, 800, 1500], 'Count', false],
        'co_detectors' => ['safety', 7, 10, 12, 'Test each unit; replace batteries', 'dwelling', [200, 400, 800], 'Count', false],
        'fire_extinguishers' => ['safety', 10, 12, 12, 'Check the gauge and pin', 'personal_property', [100, 200, 400], 'Count', false],
        'security_system' => ['safety', 10, 15, null, null, 'dwelling', [1500, 3000, 6000], null, false],
        'radon_mitigation' => ['safety', 10, 15, 24, 'Check the manometer; re-test radon every 2 years', 'dwelling', [1200, 1800, 2500], null, false],
        'water_leak_detection' => ['safety', 8, 10, 12, 'Test the automatic shutoff valve', 'dwelling', [800, 1500, 3000], null, false],
        'fire_sprinklers' => ['safety', 40, 50, 12, 'Annual inspection', 'dwelling', [8000, 15000, 25000], null, false],
        'network' => ['technology', 5, 7, null, null, 'personal_property', [500, 1500, 4000], null, false],
        'home_automation' => ['technology', 10, 15, null, null, 'dwelling', [2000, 5000, 15000], null, false],
        'security_cameras' => ['technology', 7, 10, null, null, 'dwelling', [1000, 2500, 6000], 'Count', false],
        'audio_video' => ['technology', 8, 12, null, null, 'personal_property', [2000, 8000, 25000], null, false],
        'other' => ['other', null, null, null, null, 'personal_property', null, null, false],
    ];

    /**
     * What every home is expected to have, as groups any one kind satisfies; missing groups show as
     * "not yet recorded" on the property (never as action items).
     */
    private const HOME_SYSTEM_EXPECTED = [
        'Heating' => ['furnace', 'boiler', 'heat_pump', 'ductless_mini_split'], 'Water heater' => ['water_heater_tank', 'water_heater_tankless'],
        'Electrical panel' => ['electrical_panel'], 'Roof' => ['roof'], 'Smoke detectors' => ['smoke_detectors'], 'CO detectors' => ['co_detectors'],
        'Refrigerator' => ['refrigerator'], 'Oven or range' => ['range', 'wall_oven'], 'Dishwasher' => ['dishwasher'], 'Washer' => ['washer'], 'Dryer' => ['dryer'],
    ];

    /** One catalog entry, keyed for reading; null for an unknown kind. */
    public static function homeSystem(?string $kind): ?array
    {
        $c = self::HOME_SYSTEM_CATALOG[$kind ?? ''] ?? null;
        if (! $c) {
            return null;
        }
        [$category, $lo, $hi, $months, $task, $class, $cost, $capacity, $fuel] = $c;

        return ['kind' => $kind, 'category' => $category, 'life' => $lo === null ? null : [$lo, $hi], 'service_months' => $months, 'service_task' => $task,
            'coverage_class' => $class, 'cost' => $cost, 'capacity_label' => $capacity, 'fuel' => $fuel];
    }

    /** @return list<string> */
    public static function homeSystemKinds(): array
    {
        return array_keys(self::HOME_SYSTEM_CATALOG);
    }

    /** @return array<string, list<string>> */
    public static function homeSystemExpected(?string $propertyKind): array
    {
        return in_array($propertyKind, ['land', 'commercial'], true) ? [] : self::HOME_SYSTEM_EXPECTED;
    }

    /** Registry variants for home_systems: capacity and fuel show (with the kind's own label) only where they apply. */
    public static function homeSystems(): array
    {
        $kinds = [];
        $catalog = [];
        foreach (self::HOME_SYSTEM_CATALOG as $kind => $_) {
            $c = self::homeSystem($kind);
            $kinds[$kind] = array_filter(['capacity' => $c['capacity_label'], 'fuel' => $c['fuel'] ? 'Fuel' : null,
                'installation' => in_array($kind, self::HOME_SYSTEM_INSTALLABLE, true) ? 'Installation' : null]);
            $catalog[$kind] = ['category' => $c['category'], 'life' => $c['life'], 'service_months' => $c['service_months'], 'service_task' => $c['service_task'],
                'coverage_class' => $c['coverage_class']];
        }

        return ['field' => 'kind', 'controls' => ['capacity', 'fuel', 'installation'], 'kinds' => $kinds, 'catalog' => $catalog, 'categories' => self::HOME_SYSTEM_CATEGORIES,
            'hints' => ['roof' => ['capacity' => 'e.g. asphalt architectural shingle'], 'wall_oven' => ['capacity' => 'e.g. double, 30 in'], 'countertops' => ['capacity' => 'e.g. quartz']]
                + array_fill_keys(self::HOME_SYSTEM_INSTALLABLE, ['installation' => 'Built in (cabinetry, panel-ready, slide-in, hard-wired) stays with the house: Dwelling. Freestanding moves with you: Personal property.'])];
    }
}
