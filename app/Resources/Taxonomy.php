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
            'declarations' => [], 'insurance_card' => [], 'photo' => [], 'import_file' => [], 'report' => [], 'correspondence' => [], 'other' => self::TAX + self::ORIGINAL,
        ],
        'required' => ['w2' => ['tax_year'], '1099' => ['tax_year'], 'k1' => ['tax_year'], 'tax_return' => ['tax_year']],
    ];
}
