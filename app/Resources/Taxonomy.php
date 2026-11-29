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

    public const ASSETS = [
        'field' => 'kind',
        'controls' => ['make', 'model', 'model_year', 'serial_number', 'license_plate', 'registration_number', 'registration_state', 'registration_expires_on',
            'color', 'odometer', 'odometer_as_of', 'engine_hours', 'length_ft', 'materials', 'dimensions', 'condition', 'quantity', 'unfunded_commitment'],
        'kinds' => [
            'vehicle' => ['make' => 'Make', 'model' => 'Model', 'model_year' => 'Year', 'serial_number' => 'VIN', 'license_plate' => 'License plate', 'registration_state' => 'Registration state',
                'registration_expires_on' => 'Registration expires', 'color' => 'Color', 'odometer' => 'Odometer (miles)', 'odometer_as_of' => 'Odometer read on'],
            'boat' => ['make' => 'Manufacturer', 'model' => 'Model', 'model_year' => 'Year', 'serial_number' => 'Hull ID (HIN)', 'registration_number' => 'Registration number',
                'registration_state' => 'Registration state', 'registration_expires_on' => 'Registration expires', 'length_ft' => 'Length (ft)', 'engine_hours' => 'Engine hours', 'color' => 'Hull color'],
            'trailer' => ['make' => 'Make', 'model' => 'Model', 'model_year' => 'Year', 'serial_number' => 'VIN', 'license_plate' => 'License plate', 'registration_state' => 'Registration state',
                'registration_expires_on' => 'Registration expires'],
            'aircraft' => ['make' => 'Manufacturer', 'model' => 'Model', 'model_year' => 'Year', 'serial_number' => 'Serial number', 'registration_number' => 'Tail number',
                'registration_expires_on' => 'Registration expires', 'engine_hours' => 'Airframe hours'],
            'jewelry' => ['make' => 'Designer / brand', 'materials' => 'Metal & stones', 'serial_number' => 'Certificate / grading report no.', 'condition' => 'Condition'],
            'art' => ['make' => 'Artist', 'model' => 'Title of work', 'model_year' => 'Year created', 'materials' => 'Medium', 'dimensions' => 'Dimensions',
                'serial_number' => 'Catalogue / inventory no.', 'condition' => 'Condition'],
            'collectible' => ['make' => 'Maker / issuer', 'model' => 'Item', 'model_year' => 'Year', 'serial_number' => 'Serial / certificate no.', 'condition' => 'Condition / grade', 'quantity' => 'Quantity'],
            'wine' => ['make' => 'Producer', 'model' => 'Wine', 'model_year' => 'Vintage', 'quantity' => 'Bottles', 'dimensions' => 'Bottle size'],
            'private_fund' => ['unfunded_commitment' => 'Unfunded commitment'],
            'business_interest' => ['unfunded_commitment' => 'Unfunded commitment'],
            'digital_asset' => ['serial_number' => 'Wallet / identifier'],
            'intellectual_property' => ['serial_number' => 'Registration / patent no.', 'registration_expires_on' => 'Expires'],
            'other' => ['make' => 'Make / maker', 'model' => 'Model', 'model_year' => 'Year', 'serial_number' => 'Serial number', 'condition' => 'Condition'],
        ],
        'hints' => ['vehicle' => ['serial_number' => '17 characters (no I, O or Q)'], 'trailer' => ['serial_number' => 'Up to 17 characters'], 'boat' => ['serial_number' => '12 characters, e.g. ABC12345D404']],
        'patterns' => [
            'vehicle' => ['serial_number' => ['/^[A-HJ-NPR-Z0-9]{17}$/i', 'A VIN is 17 letters and digits (never I, O or Q).']],
            'trailer' => ['serial_number' => ['/^[A-HJ-NPR-Z0-9]{5,17}$/i', 'A trailer VIN is up to 17 letters and digits (never I, O or Q).']],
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

    /** Loyalty, rewards and membership programs on a person. */
    public const PERSON_PROGRAMS = [
        'field' => 'kind',
        'controls' => ['status_level', 'status_expires_on', 'balance', 'balance_as_of', 'points_expire_on'],
        'kinds' => [
            'airline' => ['status_level' => 'Elite status', 'status_expires_on' => 'Status valid through', 'balance' => 'Miles', 'balance_as_of' => 'Balance as of', 'points_expire_on' => 'Miles expire'],
            'hotel' => ['status_level' => 'Elite status', 'status_expires_on' => 'Status valid through', 'balance' => 'Points', 'balance_as_of' => 'Balance as of', 'points_expire_on' => 'Points expire'],
            'car_rental' => ['status_level' => 'Status', 'status_expires_on' => 'Status valid through'],
            'rail' => ['status_level' => 'Status', 'balance' => 'Points', 'balance_as_of' => 'Balance as of'],
            'cruise' => ['status_level' => 'Tier', 'balance' => 'Points / nights', 'balance_as_of' => 'Balance as of'],
            'card_rewards' => ['balance' => 'Points', 'balance_as_of' => 'Balance as of'],
            'membership' => ['status_level' => 'Membership level', 'status_expires_on' => 'Renews / expires'],
            'travel_service' => ['status_level' => 'Plan', 'status_expires_on' => 'Renews / expires'],
            'other' => ['status_level' => 'Status', 'status_expires_on' => 'Valid through', 'balance' => 'Balance', 'balance_as_of' => 'Balance as of'],
        ],
        'hints' => ['travel_service' => ['status_level' => 'e.g. Priority Pass Prestige, CLEAR Plus'], 'membership' => ['status_level' => 'e.g. Executive']],
    ];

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
}
