<?php

namespace App\Resources;

/**
 * Canonical registry of workspace resources. Drives validation, visibility, the generic REST API,
 * OpenAPI/TypeScript generation and the generic UI forms.
 *
 * Field DSL: type[!] where ! = required. Types: s (string), t (text), i (int), y (year), m (money),
 * q (quantity), p (price), r (rate), f (fraction), pct, d (date), dt (datetime), b (bool), j (json),
 * cur (ISO 4217), e:a|b (enum), ref:resource, poly (ULID whose type is in the sibling *_type field).
 * A leading ~ marks server-managed (read-only) fields.
 */
final class Registry
{
    public const TITLE_FIELDS = ['name', 'display_name', 'title', 'employer_name', 'company_name', 'coverage', 'carrier', 'description'];

    private const ACCOUNT_KINDS = 'checking|savings|money_market|cd|treasury|brokerage|ira|roth_ira|sep_ira|solo_401k|401k|roth_401k|403b|457b|hsa|529|utma|crypto|private_fund|business|credit_card|loan|mortgage|heloc|other';
    private const TAX_BUCKETS = 'taxable|pretax|roth|hsa|education|tax_exempt|none';
    private const TXN_KINDS = 'spend|income|transfer|buy|sell|dividend|interest|fee|contribution|withdrawal|reinvest|split|corporate_action|tax|refund|payment|adjustment|other';
    private const VALUE_STATES = 'actual|provisional|projected|override';
    private const PROPERTY_KINDS = 'primary|second_home|rental_ltr|rental_str|mixed|land|commercial';
    private const POLICY_KINDS = 'homeowners|flood|auto|boat|jewelry|valuable_articles|umbrella|term_life|whole_life|universal_life|variable_life|permanent_life|group_life|disability|long_term_care|health|cyber|general_liability|professional_liability|business_owners|workers_comp|other';
    private const CLAIM_STAGES = 'reported|opened|inspection|contractor_assessment|submitted|negotiation|approved|paid|repairs|closed|denied|withdrawn';
    private const CLAIM_CAUSES = 'wind|storm|water|hail|fire|smoke|theft|vandalism|flood|freeze|lightning|collision|liability|other';
    private const SUBJECT_TYPES = 'account|asset|property|liability|policy|entity|person|holding|document|trust|plan|equity_grant';

    private const PERSON_DOC_KINDS = 'passport|passport_card|drivers_license|state_id|real_id|birth_certificate|social_security_card|global_entry|tsa_precheck|nexus|'
        .'green_card|visa|naturalization_certificate|marriage_certificate|divorce_decree|adoption_record|death_certificate|military_id|dd214|medicare_card|'
        .'health_insurance_card|vaccination_record|professional_license|firearm_license|hunting_fishing_license|boating_license|school_id|other';

    /**
     * Confidential columns, sealed at rest (App\Support\Confidential). Anything the server needs to query, match or
     * aggregate on (names, amounts, dates, kinds, statuses, references, merchants, addresses used for lookups) stays clear;
     * the free text, identifiers, contact details, medical details and estate terms around them are sealed.
     */
    public const CONFIDENTIAL = [
        'persons' => ['notes', 'email', 'phone'],
        'person_documents' => ['original_location', 'details', 'history', 'notes'],
        'person_programs' => ['notes', 'history'],
        'person_medical' => ['blood_type', 'allergies', 'medications', 'conditions', 'emergency_notes'],
        'education_records' => ['notes'],
        'relationships' => ['notes'],
        'households' => ['address_line'],
        'legal_entities' => ['ein_last4', 'principal_address', 'notes'],
        'contacts' => ['email', 'phone', 'address', 'notes'],
        'decisions' => ['context', 'decision'],
        'meetings' => ['minutes'],
        'family_goals' => ['notes'],
        'legal_obligations' => ['confirmation', 'notes'],
        'tasks' => ['description'],
        'emergency_binders' => ['instructions'],
        'trust_details' => ['distribution_terms'],
        'beneficiary_designations' => ['conditions'],
        'authority_roles' => ['conditions'],
        'estate_documents' => ['original_location', 'provisions'],
        'accounts' => ['restrictions'],
        'transactions' => ['notes'],
        'assets' => ['location'],
        'asset_documents' => ['original_location', 'details', 'history', 'notes'],
        'valuations' => ['rationale'],
        'employment_roles' => ['notes'],
        'employment_benefits' => ['notes'],
        'equity_exit_models' => ['notes'],
        'tax_units' => ['notes'],
        'tax_residencies' => ['evidence'],
        'tax_inputs' => ['override_reason'],
        'tax_strategies' => ['professional_feedback'],
        'property_documents' => ['number', 'original_location', 'details', 'history', 'notes'],
        'property_scenarios' => ['notes'],
        'property_tax_years' => ['notes'],
        'property_tax_installments' => ['notes'],
        'recorded_instruments' => ['notes'],
        'property_improvements' => ['notes'],
        'property_expenses' => ['notes'],
        'home_systems' => ['replacement_cost_note', 'notes'],
        'home_system_warranties' => ['registration_number', 'notes'],
        'home_system_services' => ['notes'],
        'insurance_policies' => ['notes'],
        'policy_premiums' => ['notes'],
        'policy_values' => ['notes'],
        'insurance_shopping_cases' => ['decision'],
        'insurance_quotes' => ['notes'],
        'insurance_claims' => ['claim_number', 'adjuster_contact', 'notes'],
        'claim_events' => ['notes'],
        'claim_quotes' => ['scope', 'exclusions', 'notes'],
        'claim_items' => ['reason'],
        'claim_payments' => ['reference', 'notes'],
        'forecast_scenarios' => ['notes'],
        'ss_profiles' => ['notes'],
        'college_plans' => ['notes'],
        'documents' => ['original_location'],
        'document_extractions' => ['fields', 'overrides'],
    ];

    public static function all(): array
    {
        static $defs = null;

        return $defs ??= self::definitions();
    }

    public static function get(string $type): ?array
    {
        $d = self::all()[$type] ?? null;

        return $d ? $d + ['type' => $type] : null;
    }

    /** Map of polymorphic subject_type values to resource types. */
    public const SUBJECT_MAP = [
        'account' => 'accounts', 'asset' => 'assets', 'property' => 'properties', 'liability' => 'liabilities',
        'policy' => 'insurance_policies', 'entity' => 'legal_entities', 'person' => 'persons', 'holding' => 'holdings',
        'document' => 'documents', 'trust' => 'legal_entities', 'plan' => 'plans', 'equity_grant' => 'equity_grants',
        'transaction' => 'transactions', 'tax_unit' => 'tax_units', 'estate_document' => 'estate_documents',
        'contact' => 'contacts', 'payroll_snapshot' => 'payroll_snapshots', 'tax_run' => 'tax_runs', 'employment' => 'employments',
        'improvement' => 'property_improvements', 'home_system' => 'home_systems', 'claim' => 'insurance_claims',
    ];

    private static function definitions(): array
    {
        return [
            // ---------------- Household ----------------
            'persons' => [
                'domain' => 'household', 'label' => 'People', 'title' => 'display_name', 'order' => ['display_name', 'asc'],
                'fields' => [
                    'display_name' => 's!', 'legal_name' => 's', 'birth_date' => 'd', 'death_date' => 'd', 'citizenship' => 's',
                    'is_us_citizen' => 'b', 'ssn_last4' => 's', 'email' => 's', 'phone' => 's', 'life_expectancy_age' => 'i', 'notes' => 't',
                ],
                'list' => ['display_name', 'birth_date', 'email'],
                'search' => ['display_name', 'legal_name'],
                'sensitive' => ['ssn_last4' => 'identity', 'email' => 'identity', 'phone' => 'identity'],
                'casts' => ['ssn_last4' => 'encrypted'],
                'patterns' => ['ssn_last4' => '/^\d{4}$/'],
                'options' => ['citizenship' => 'countries'],
            ],
            'person_documents' => [
                'domain' => 'household', 'label' => 'IDs & vital records', 'title' => 'label', 'order' => ['expires_on', 'asc'], 'parent' => 'person_id',
                'fields' => [
                    'person_id' => 'ref:persons!', 'kind' => 'e:'.self::PERSON_DOC_KINDS.'!', 'label' => 's', 'number_last4' => 's', 'issuing_authority' => 's',
                    'issued_on' => 'd', 'expires_on' => 'd', 'renew_reminder_days' => 'i', 'status' => 'e:current|renewing|expired|lost|replaced',
                    'original_location' => 's', 'document_id' => 'ref:documents', 'details' => 'j', 'history' => '~j', 'notes' => 't',
                ],
                'list' => ['person_id', 'kind', 'label', 'issuing_authority', 'expires_on', 'status'],
                'sensitive' => ['number_last4' => 'identity'],
                'casts' => ['number_last4' => 'encrypted'],
                'patterns' => ['number_last4' => '/^[A-Za-z0-9]{2,4}$/'],
                'suggest' => ['issuing_authority' => 'id_authorities'],
                'variants' => Taxonomy::PERSON_DOCUMENTS,
            ],
            'person_programs' => [
                'domain' => 'household', 'label' => 'Programs & memberships', 'title' => 'program', 'order' => ['program', 'asc'], 'parent' => 'person_id',
                'fields' => [
                    'person_id' => 'ref:persons!', 'kind' => 'e:airline|hotel|car_rental|rail|cruise|card_rewards|membership|travel_service|voucher|other!', 'program' => 's!',
                    'member_number' => 's', 'status_level' => 's', 'status_rank' => 'i', 'status_expires_on' => 'd', 'next_level' => 's', 'status_points' => 'i',
                    'points_to_next_level' => 'i', 'balance' => 'i', 'currency' => 'e:miles|points|nights|credits|dollars|other', 'balance_as_of' => 'd',
                    'point_value_cents' => 'p', 'estimated_value' => '~m', 'face_value' => 'm', 'card_last4' => 's', 'expiring_balance' => 'i', 'points_expire_on' => 'd',
                    'lifetime_points' => 'i', 'ytd_points' => 'i', 'member_since' => 'd', 'last_activity_on' => 'd', 'alliance' => 's',
                    'document_id' => 'ref:documents', 'notes' => 't',
                    'sub_accounts' => '~j', 'history' => '~j', 'provider_code' => '~s', 'external_id' => '~s', 'source' => '~s', 'source_ref' => '~s', 'synced_at' => '~dt', 'sync_error' => '~s',
                ],
                'list' => ['program', 'person_id', 'kind', 'status_level', 'balance', 'currency', 'estimated_value', 'points_expire_on', 'status_expires_on', 'synced_at'],
                'search' => ['program'],
                'sensitive' => ['member_number' => 'identity', 'card_last4' => 'identity'],
                'casts' => ['member_number' => 'encrypted', 'card_last4' => 'encrypted'],
                'patterns' => ['card_last4' => '/^[A-Za-z0-9]{1,4}$/'],
                'suggest' => ['program' => 'programs', 'alliance' => 'alliances'],
                'variants' => Taxonomy::PERSON_PROGRAMS,
            ],
            'person_medical' => [
                'domain' => 'household', 'label' => 'Medical & emergency info', 'parent' => 'person_id',
                'fields' => [
                    'person_id' => 'ref:persons!', 'blood_type' => 'e:O+|O-|A+|A-|B+|B-|AB+|AB-|unknown', 'allergies' => 't', 'medications' => 't', 'conditions' => 't',
                    'primary_physician_contact_id' => 'ref:contacts', 'dentist_contact_id' => 'ref:contacts', 'preferred_hospital' => 's', 'organ_donor' => 'b', 'emergency_notes' => 't',
                ],
                'list' => ['person_id', 'blood_type', 'primary_physician_contact_id', 'preferred_hospital'],
                'sensitive' => ['blood_type' => 'identity', 'allergies' => 'identity', 'medications' => 'identity', 'conditions' => 'identity', 'emergency_notes' => 'identity'],
            ],
            'education_records' => [
                'domain' => 'household', 'label' => 'Education', 'title' => 'institution', 'order' => ['start_on', 'desc'], 'parent' => 'person_id',
                'fields' => [
                    'person_id' => 'ref:persons!', 'institution' => 's!', 'level' => 'e:preschool|elementary|middle_school|high_school|undergraduate|graduate|professional|certificate|other!',
                    'program' => 's', 'start_on' => 'd', 'end_on' => 'd', 'graduation_year' => 'y', 'status' => 'e:planned|enrolled|graduated|withdrawn',
                    'annual_cost' => 'm', 'notes' => 't',
                ],
                'list' => ['person_id', 'institution', 'level', 'graduation_year', 'status', 'annual_cost'],
            ],
            'relationships' => [
                'domain' => 'household', 'label' => 'Relationships',
                'fields' => [
                    'person_id' => 'ref:persons!', 'related_person_id' => 'ref:persons!',
                    'kind' => 'e:spouse|domestic_partner|former_spouse|parent|child|stepparent|stepchild|sibling|grandparent|grandchild|guardian|ward|in_law|other!',
                    'effective_from' => 'd', 'effective_to' => 'd', 'notes' => 't',
                ],
                'list' => ['person_id', 'kind', 'related_person_id', 'effective_from'],
            ],
            'households' => [
                'domain' => 'household', 'label' => 'Households', 'title' => 'name',
                'fields' => ['name' => 's!', 'address_line' => 's', 'city' => 's', 'state' => 's', 'postal_code' => 's', 'effective_from' => 'd', 'effective_to' => 'd'],
                'list' => ['name', 'city', 'state'],
                'sensitive' => ['address_line' => 'identity'],
                'options' => ['state' => 'us_states'],
            ],
            'household_members' => [
                'domain' => 'household', 'label' => 'Household members', 'parent' => 'household_id',
                'fields' => ['household_id' => 'ref:households!', 'person_id' => 'ref:persons!', 'role' => 'e:head|spouse|dependent|member', 'effective_from' => 'd', 'effective_to' => 'd'],
                'list' => ['household_id', 'person_id', 'role'],
            ],
            'ownership_interests' => [
                'domain' => 'household', 'label' => 'Ownership interests',
                'fields' => [
                    'owner_type' => 'e:person|entity!', 'owner_id' => 'poly!',
                    'subject_type' => 'e:'.self::SUBJECT_TYPES.'!', 'subject_id' => 'poly!',
                    'basis' => 'e:legal_title|beneficial|economic|voting', 'fraction' => 'f!',
                    'title_form' => 'e:sole|jtwros|tenancy_by_entirety|community|tenants_in_common|trust|entity',
                    'capacity' => 'e:individual|trustee|custodian|nominee|agent', 'interest_class' => 's', 'units' => 'q',
                    'effective_from' => 'd', 'effective_to' => 'd', 'evidence_document_id' => 'ref:documents',
                ],
                'list' => ['owner_type', 'owner_id', 'subject_type', 'subject_id', 'basis', 'fraction', 'title_form'],
                'poly' => ['owner_id' => 'owner_type', 'subject_id' => 'subject_type'],
            ],

            // ---------------- Governance & legal ----------------
            'legal_entities' => [
                'domain' => 'governance', 'label' => 'Entities & trusts', 'title' => 'name',
                'fields' => [
                    'name' => 's!', 'kind' => 'e:llc|corporation|s_corp|c_corp|partnership|trust|estate|foundation|sole_prop|other!',
                    'jurisdiction' => 's', 'formed_on' => 'd', 'dissolved_on' => 'd', 'ein_last4' => 's',
                    'tax_classification' => 'e:disregarded|partnership|s_corp|c_corp|grantor_trust|complex_trust|simple_trust|estate|exempt|none',
                    'fiscal_year_end' => 's', 'accounting_basis' => 'e:cash|accrual', 'registered_agent' => 's',
                    'status' => 'e:active|dormant|dissolved', 'state_entity_id' => 's', 'naics_code' => 's', 'principal_address' => 't',
                    'has_employees' => 'b', 'pays_contractors' => 'b', 'collects_sales_tax' => 'b', 'sales_tax_frequency' => 'e:monthly|quarterly|annual',
                    'foreign_states' => 'j', 'auto_filings' => 'b', 'notes' => 't',
                ],
                'list' => ['name', 'kind', 'jurisdiction', 'tax_classification', 'status'],
                'search' => ['name'],
                'patterns' => ['ein_last4' => '/^\d{4}$/', 'fiscal_year_end' => '/^\d{2}-\d{2}$/'],
                'suggest' => ['jurisdiction' => 'us_states'],
            ],
            'entity_classifications' => [
                'domain' => 'governance', 'label' => 'Classification history', 'parent' => 'entity_id',
                'fields' => ['entity_id' => 'ref:legal_entities!', 'classification' => 's!', 'election_form' => 's', 'effective_from' => 'd!', 'effective_to' => 'd', 'evidence_document_id' => 'ref:documents'],
                'list' => ['entity_id', 'classification', 'effective_from', 'effective_to'],
            ],
            'control_roles' => [
                'domain' => 'governance', 'label' => 'Control roles', 'parent' => 'entity_id',
                'fields' => ['entity_id' => 'ref:legal_entities!', 'person_id' => 'ref:persons!', 'role' => 'e:manager|member|officer|director|trustee|successor_trustee|protector|signatory|registered_agent|executor!', 'effective_from' => 'd', 'effective_to' => 'd'],
                'list' => ['entity_id', 'person_id', 'role', 'effective_from'],
            ],
            'contacts' => [
                'domain' => 'governance', 'label' => 'Professional & emergency contacts', 'title' => 'name',
                'fields' => [
                    'name' => 's!', 'kind' => 'e:cpa|attorney|advisor|broker|insurance_agent|banker|physician|contractor|vendor|emergency|custodian|trustee|other!',
                    'organization' => 's', 'email' => 's', 'phone' => 's', 'address' => 't', 'notes' => 't', 'emergency' => 'b',
                ],
                'list' => ['name', 'kind', 'organization', 'emergency'],
                'search' => ['name', 'organization'],
            ],
            'decisions' => [
                'domain' => 'governance', 'label' => 'Decision log', 'title' => 'title', 'order' => ['decided_on', 'desc'],
                'fields' => ['title' => 's!', 'decided_on' => 'd!', 'context' => 't', 'decision' => 't!', 'participants' => 'j', 'references' => 'j', 'revisit_on' => 'd'],
                'list' => ['title', 'decided_on', 'revisit_on'],
            ],
            'meetings' => [
                'domain' => 'governance', 'label' => 'Family meetings', 'title' => 'title', 'order' => ['scheduled_at', 'desc'],
                'fields' => ['title' => 's!', 'scheduled_at' => 'dt!', 'cadence' => 'e:monthly|quarterly|semiannual|annual|adhoc', 'agenda' => 'j', 'minutes' => 't'],
                'list' => ['title', 'scheduled_at', 'cadence'],
            ],
            'family_goals' => [
                'domain' => 'planning', 'label' => 'Family goals', 'title' => 'title',
                'fields' => [
                    'title' => 's!', 'kind' => 'e:savings|education|home|retirement|giving|legacy|debt_freedom|travel|other',
                    'person_id' => 'ref:persons', 'target_amount' => 'm', 'target_date' => 'd',
                    'priority' => 'e:essential|important|aspirational', 'status' => 'e:active|achieved|paused|abandoned', 'notes' => 't',
                ],
                'list' => ['title', 'kind', 'target_amount', 'target_date', 'priority', 'status'],
            ],
            'legal_obligations' => [
                'domain' => 'governance', 'label' => 'Filings & obligations', 'title' => 'title', 'order' => ['due_on', 'asc'],
                'fields' => [
                    'title' => 's!', 'kind' => 'e:annual_report|franchise_tax|boi_report|income_tax_return|partnership_return|trust_return|gift_return|estate_return|information_return|payroll_return|sales_tax|license|insurance_audit|other!',
                    'entity_id' => 'ref:legal_entities', 'jurisdiction' => 's', 'due_on' => 'd!', 'recurrence' => 'e:annual|quarterly|monthly|none',
                    'status' => 'e:open|prepared|extended|filed|waived|na', 'responsible_person_id' => 'ref:persons', 'form' => 's', 'authority' => 's',
                    'period' => '~s', 'period_start' => '~d', 'period_end' => '~d', 'rule_key' => '~s', 'generated' => '~b',
                    'fee' => 'm', 'portal_url' => 's', 'filed_on' => 'd', 'confirmation' => 's', 'amount_paid' => 'm', 'document_id' => 'ref:documents', 'notes' => 't',
                ],
                'list' => ['title', 'form', 'entity_id', 'period', 'due_on', 'fee', 'status', 'authority', 'jurisdiction', 'filed_on', 'confirmation', 'amount_paid'],
                'suggest' => ['jurisdiction' => 'us_states'],
            ],
            'tasks' => [
                'domain' => 'dynamic', 'label' => 'Tasks', 'title' => 'title', 'order' => ['due_on', 'asc'],
                'fields' => [
                    'domain' => 'e:household|ledger|portfolio|compensation|real_estate|assets|debt|tax|planning|estate|insurance|vault|governance',
                    'title' => 's!', 'description' => 't', 'due_on' => 'd', 'status' => 'e:open|in_progress|done|cancelled',
                    'priority' => 'e:low|normal|high', 'assignee_membership_id' => 's', 'related_type' => 's', 'related_id' => 's',
                ],
                'list' => ['title', 'due_on', 'status', 'priority'],
            ],
            'emergency_binders' => [
                'domain' => 'governance', 'label' => 'Emergency binders', 'title' => 'name',
                'fields' => ['name' => 's!', 'instructions' => 't', 'contents' => 'j!', 'recipient_membership_ids' => 'j', 'release_hours' => 'i', 'requires_secondary_approval' => 'b'],
                'list' => ['name', 'release_hours', 'requires_secondary_approval'],
            ],

            // ---------------- Estate ----------------
            'trust_details' => [
                'domain' => 'estate', 'label' => 'Trust details', 'parent' => 'entity_id',
                'fields' => [
                    'entity_id' => 'ref:legal_entities!', 'trust_type' => 'e:revocable_living|ilit|grat|slat|idgt|dynasty|qprt|crt|clat|special_needs|testamentary|other!',
                    'revocable' => 'b', 'grantor_trust' => 'b', 'settlor_person_ids' => 'j', 'governing_law' => 's',
                    'funding_status' => 'e:unfunded|partial|funded|unknown', 'distribution_terms' => 'j', 'gst_exempt' => 'b', 'crummey_powers' => 'b',
                ],
                'list' => ['entity_id', 'trust_type', 'revocable', 'funding_status'],
                'suggest' => ['governing_law' => 'us_states'],
            ],
            'beneficiary_designations' => [
                'domain' => 'estate', 'label' => 'Beneficiary designations',
                'fields' => [
                    'subject_type' => 'e:account|policy|asset|trust|will|property!', 'subject_id' => 'poly!',
                    'beneficiary_type' => 'e:person|entity|class|estate|charity!', 'beneficiary_id' => 'poly', 'beneficiary_label' => 's',
                    'tier' => 'e:primary|contingent|remainder', 'share_fraction' => 'f!', 'per_stirpes' => 'b', 'conditions' => 'j',
                    'effective_from' => 'd', 'verified_on' => 'd', 'evidence_document_id' => 'ref:documents',
                ],
                'list' => ['subject_type', 'subject_id', 'beneficiary_type', 'beneficiary_id', 'tier', 'share_fraction', 'verified_on'],
                'poly' => ['subject_id' => 'subject_type', 'beneficiary_id' => 'beneficiary_type'],
            ],
            'authority_roles' => [
                'domain' => 'estate', 'label' => 'Authority & successors',
                'fields' => [
                    'kind' => 'e:guardian|poa_agent|healthcare_proxy|executor|successor_trustee|trustee|emergency_contact|delegate|successor_admin|custodian!',
                    'holder_person_id' => 'ref:persons', 'holder_contact_id' => 'ref:contacts', 'subject_type' => 'e:person|entity|account|trust',
                    'subject_id' => 'poly', 'order' => 'i', 'effective_from' => 'd', 'effective_to' => 'd', 'conditions' => 't', 'evidence_document_id' => 'ref:documents',
                ],
                'list' => ['kind', 'holder_person_id', 'holder_contact_id', 'subject_type', 'order'],
                'poly' => ['subject_id' => 'subject_type'],
            ],
            'estate_documents' => [
                'ref_filters' => ['supersedes_id' => ['person_id' => 'person_id']],
                'domain' => 'estate', 'label' => 'Estate documents', 'title' => 'title',
                'fields' => [
                    'kind' => 'e:will|codicil|revocable_trust|irrevocable_trust|trust_amendment|poa_financial|healthcare_directive|healthcare_proxy|guardianship|letter_of_instruction|prenup|postnup|buy_sell|other!',
                    'title' => 's!', 'person_id' => 'ref:persons', 'entity_id' => 'ref:legal_entities', 'executed_on' => 'd', 'review_due_on' => 'd',
                    'original_location' => 's', 'witness_status' => 'e:na|complete|missing|unknown', 'notary_status' => 'e:na|complete|missing|unknown',
                    'attorney_contact_id' => 'ref:contacts', 'document_id' => 'ref:documents', 'supersedes_id' => 'ref:estate_documents',
                    'status' => 'e:draft|executed|superseded|revoked', 'provisions' => 'j',
                ],
                'list' => ['title', 'kind', 'person_id', 'executed_on', 'review_due_on', 'status'],
                'variants' => Taxonomy::ESTATE_DOCUMENTS,
            ],
            'estate_scenarios' => [
                'domain' => 'estate', 'label' => 'Estate scenarios', 'title' => 'name',
                'fields' => ['name' => 's!', 'death_order' => 'j!', 'assumed_year' => 'y!', 'assumptions' => 'j', 'overrides' => 'j'],
                'list' => ['name', 'assumed_year'],
            ],
            'estate_runs' => [
                'domain' => 'estate', 'label' => 'Estate runs', 'readonly' => true, 'order' => ['created_at', 'desc'], 'parent' => 'scenario_id',
                'fields' => ['scenario_id' => 'ref:estate_scenarios!', 'status' => '~s', 'engine_version' => '~s', 'input_hash' => '~s', 'summary' => '~j', 'flows' => '~j', 'unresolved' => '~j', 'input_manifest' => '~j', 'job_id' => '~s'],
                'list' => ['scenario_id', 'status', 'created_at'],
            ],

            // ---------------- Ledger ----------------
            'source_connections' => [
                'domain' => 'ledger', 'label' => 'Data sources', 'title' => 'label',
                'fields' => [
                    'provider' => 'e:monarch|snowball|invoices|property_manager|bank|broker|payroll|ssa|manual|other!', 'label' => 's!',
                    'mode' => 'e:file|api|mcp', 'status' => '~s', 'config' => 'j', 'freshness_hours' => 'i',
                    'last_sync_at' => '~dt', 'last_success_at' => '~dt', 'last_error' => '~t',
                    'auth_kind' => '~s', 'server_url' => '~s', 'credential_hint' => '~s', 'credential_set_at' => '~dt', 'token_expires_at' => '~dt',
                    'tool_map' => '~j', 'last_sync_stats' => '~j', 'approved_at' => '~dt', 'sync_interval_hours' => 'i', 'last_job_id' => '~s', 'next_sync_at' => '~dt',
                    'sync_at' => '~s', 'schedule_paused' => '~b',
                ],
                'heavy' => ['tool_catalog', 'last_preview'],
                'list' => ['label', 'provider', 'mode', 'status', 'last_success_at'],
            ],
            'business_ledger_lines' => [
                'domain' => 'ledger', 'label' => 'Business books (cash basis)', 'readonly' => true, 'order' => ['posted_on', 'desc'], 'parent' => 'entity_id',
                'fields' => [
                    'entity_id' => '~s', 'connection_id' => '~s', 'external_id' => '~s', 'posted_on' => '~d', 'account_ref' => '~s', 'account_code' => '~s',
                    'account_name' => '~s', 'account_type' => '~s', 'amount' => '~m', 'description' => '~s', 'source_key' => '~s',
                ],
                'list' => ['posted_on', 'account_name', 'account_type', 'amount', 'description'],
                'filters' => ['entity_id', 'connection_id', 'account_type'],
                'date' => 'posted_on',
            ],
            'source_discrepancies' => [
                'domain' => 'ledger', 'label' => 'Source conflicts', 'readonly' => true, 'order' => ['last_seen_at', 'desc'],
                'fields' => [
                    'entity_type' => '~s', 'entity_id' => '~s', 'kind' => '~s', 'field' => '~s', 'observed' => '~j', 'difference' => '~q',
                    'candidate_id' => '~s', 'status' => '~s', 'resolution' => '~t', 'resolved_at' => '~dt', 'last_seen_at' => '~dt',
                ],
                'list' => ['entity_type', 'kind', 'field', 'difference', 'status', 'last_seen_at'],
                'filters' => ['entity_type', 'entity_id', 'kind'],
            ],
            'accounts' => [
                'domain' => 'ledger', 'label' => 'Accounts', 'title' => 'name', 'order' => ['name', 'asc'],
                'fields' => [
                    'name' => 's!', 'institution' => 's', 'kind' => 'e:'.self::ACCOUNT_KINDS.'!', 'tax_bucket' => 'e:'.self::TAX_BUCKETS,
                    'currency' => 'cur', 'mask' => 's', 'owner_person_id' => '~ref:persons', 'owner_entity_id' => '~ref:legal_entities', 'beneficiary_person_id' => 'ref:persons',
                    'connection_id' => 'ref:source_connections', 'external_ref' => 's', 'opened_on' => 'd', 'closed_on' => 'd',
                    'status' => 'e:open|closed|frozen', 'liquidity' => 'e:daily|t_plus|monthly|quarterly|restricted|illiquid', 'restrictions' => 't', 'is_liability' => 'b',
                    'visibility' => '~e:visible|hidden|ignored', 'visibility_reason' => '~s', 'source_roles' => '~j',
                ],
                'list' => ['name', 'institution', 'kind', 'tax_bucket', 'owner_person_id', 'status', 'visibility'],
                'search' => ['name', 'institution'],
                'patterns' => ['mask' => '/^\d{2,4}$/'],
            ],
            // What a data source calls an institution → what this family calls it, and where its logo comes from.
            'institution_rules' => [
                'domain' => 'ledger', 'label' => 'Institution rules', 'title' => 'match_text', 'unscoped' => true, 'order' => ['position', 'asc'],
                'fields' => [
                    'match_text' => 's!', 'match_field' => 'e:either|institution|name', 'provider' => 'e:'.implode('|', array_keys(\App\Services\Integrations\IntegrationService::PROVIDERS)),
                    'set_institution' => 's', 'logo_domain' => 's', 'rename_to' => 's', 'position' => 'i', 'active' => 'b', 'notes' => 't',
                ],
                'list' => ['match_text', 'match_field', 'provider', 'set_institution', 'logo_domain', 'rename_to', 'active'],
                'search' => ['match_text', 'set_institution', 'rename_to'],
                'patterns' => ['logo_domain' => '/^[a-z0-9-]+(\.[a-z0-9-]+)*\.[a-z]{2,}$/i', 'match_text' => '/^.{2,120}$/u'],
            ],
            'transactions' => [
                'ref_filters' => ['split_parent_id' => ['account_id' => 'account_id']],
                'domain' => 'ledger', 'label' => 'Transactions', 'title' => 'description', 'order' => ['posted_on', 'desc'], 'parent' => 'account_id',
                'fields' => [
                    'account_id' => 'ref:accounts!', 'posted_on' => 'd!', 'amount' => 'm!', 'currency' => 'cur', 'kind' => 'e:'.self::TXN_KINDS.'!',
                    'description' => 's', 'merchant' => 's', 'category' => 's', 'instrument_id' => 'ref:instruments', 'quantity' => 'q', 'price' => 'p',
                    'fees' => 'm', 'external_id' => '~s', 'fx_rate' => 'p', 'amount_base' => '~m', 'source' => '~s', 'value_state' => 'e:'.self::VALUE_STATES,
                    'override_reason' => 't', 'batch_id' => '~s', 'superseded_by_id' => '~s', 'transfer_group' => 's', 'split_parent_id' => 'ref:transactions',
                    'tags' => 'j', 'notes' => 't', 'tax_candidate' => 'b', 'tax_category' => 's', 'business_purpose' => 's', 'entity_id' => 'ref:legal_entities',
                ],
                'list' => ['posted_on', 'account_id', 'description', 'category', 'kind', 'amount', 'source'],
                'search' => ['description', 'merchant', 'category'],
                'filters' => ['account_id', 'kind', 'category', 'tax_candidate', 'batch_id'],
                'date' => 'posted_on',
            ],
            'balance_snapshots' => [
                'domain' => 'ledger', 'label' => 'Balances', 'order' => ['as_of', 'desc'], 'parent' => 'account_id',
                'fields' => ['account_id' => 'ref:accounts!', 'as_of' => 'd!', 'balance' => 'm!', 'currency' => 'cur', 'source' => '~s', 'value_state' => 'e:'.self::VALUE_STATES],
                'list' => ['account_id', 'as_of', 'balance', 'currency'],
                'date' => 'as_of',
            ],
            'import_profiles' => [
                'domain' => 'ledger', 'label' => 'Import profiles', 'title' => 'name',
                'fields' => ['provider' => 'e:monarch|snowball|invoices|property_manager|generic_csv!', 'name' => 's!', 'version' => '~i', 'status' => '~s', 'mapping' => 'j!', 'account_map' => 'j', 'category_map' => 'j', 'rules' => 'j', 'approved_at' => '~dt'],
                'list' => ['name', 'provider', 'version', 'status'],
            ],
            'import_batches' => [
                'domain' => 'ledger', 'label' => 'Imports', 'readonly' => true, 'order' => ['created_at', 'desc'],
                'fields' => ['provider' => '~s', 'connection_id' => '~s', 'profile_id' => '~s', 'status' => '~s', 'row_count' => '~i', 'stats' => '~j', 'coverage' => '~j', 'reconciliation' => '~j', 'committed_at' => '~dt', 'reversed_at' => '~dt', 'job_id' => '~s', 'document_id' => '~s'],
                'list' => ['provider', 'status', 'row_count', 'created_at', 'committed_at'],
            ],
            'books' => [
                'domain' => 'ledger', 'label' => 'Books', 'title' => 'name',
                'fields' => ['name' => 's!', 'owner_type' => 'e:household|entity', 'owner_id' => 's', 'functional_currency' => 'cur', 'basis' => 'e:cash|accrual'],
                'list' => ['name', 'owner_type', 'functional_currency', 'basis'],
            ],
            'journal_entries' => [
                'domain' => 'ledger', 'label' => 'Journal entries', 'readonly' => true, 'order' => ['entry_date', 'desc'],
                'fields' => ['book_id' => '~s', 'entry_date' => '~d', 'memo' => '~s', 'source_type' => '~s', 'source_id' => '~s', 'reversal_of_id' => '~s', 'status' => '~s'],
                'list' => ['entry_date', 'memo', 'source_type', 'status'],
            ],
            'annual_snapshots' => [
                'domain' => 'ledger', 'label' => 'Year close', 'readonly' => true, 'order' => ['year', 'desc'],
                'fields' => ['year' => '~y', 'basis' => '~s', 'view' => '~s', 'version' => '~i', 'status' => '~s', 'data' => '~j', 'bridge' => '~j', 'coverage' => '~j', 'reopen_reason' => '~t', 'closed_at' => '~dt', 'content_hash' => '~s', 'supersedes_id' => '~s'],
                'list' => ['year', 'view', 'version', 'status', 'closed_at'],
            ],

            // ---------------- Portfolio ----------------
            'instruments' => [
                'domain' => 'portfolio', 'label' => 'Instruments', 'title' => 'symbol', 'unscoped' => true, 'order' => ['symbol', 'asc'],
                'fields' => [
                    'symbol' => 's!', 'name' => 's', 'kind' => 'e:equity|etf|mutual_fund|bond|treasury|cd|money_market|cash|crypto|option|private|reit|other',
                    'asset_class' => 'e:us_equity|intl_equity|em_equity|bonds|tips|munis|cash|real_estate|commodities|alternatives|crypto|private_equity|private_credit',
                    'currency' => 'cur', 'cusip' => 's', 'isin' => 's', 'sector' => 's', 'issuer' => 's', 'country' => 's',
                    'last_price' => 'p', 'last_price_on' => 'd', 'price_source' => 's',
                ],
                'list' => ['symbol', 'name', 'kind', 'asset_class', 'sector', 'last_price', 'last_price_on'],
                'search' => ['symbol', 'name'],
            ],
            'holdings' => [
                'domain' => 'portfolio', 'label' => 'Holdings', 'order' => ['as_of', 'desc'], 'parent' => 'account_id',
                'fields' => [
                    'account_id' => 'ref:accounts!', 'instrument_id' => 'ref:instruments!', 'as_of' => 'd!', 'quantity' => 'q!', 'price' => 'p',
                    'market_value' => 'm', 'cost_basis' => 'm', 'currency' => 'cur', 'price_as_of' => 'd', 'source' => '~s', 'value_state' => 'e:'.self::VALUE_STATES,
                ],
                'list' => ['account_id', 'instrument_id', 'as_of', 'quantity', 'price', 'market_value', 'cost_basis'],
                'date' => 'as_of',
            ],
            'portfolio_metrics' => [
                'domain' => 'portfolio', 'label' => 'Portfolio analytics', 'readonly' => true, 'order' => ['as_of', 'desc'], 'parent' => 'account_id',
                'fields' => ['account_id' => '~s', 'as_of' => '~d', 'market_value' => '~m', 'cost_basis' => '~m', 'total_return' => '~m', 'total_return_pct' => '~s',
                    'dividends_received' => '~m', 'dividend_forecast_1y' => '~m', 'dividend_yield' => '~s', 'daily_change' => '~m', 'cash' => '~m'],
                'list' => ['account_id', 'as_of', 'market_value', 'total_return', 'dividends_received'],
                'date' => 'as_of',
            ],
            'lots' => [
                'ref_filters' => ['source_transaction_id' => ['account_id' => 'account_id']],
                'domain' => 'portfolio', 'label' => 'Tax lots', 'order' => ['acquired_on', 'asc'], 'parent' => 'account_id',
                'fields' => [
                    'account_id' => 'ref:accounts!', 'instrument_id' => 'ref:instruments!', 'acquired_on' => 'd!', 'quantity' => 'q!', 'remaining_quantity' => 'q!',
                    'cost_basis' => 'm!', 'basis_adjustment' => 'm', 'currency' => 'cur', 'origin' => 'e:purchase|reinvest|rsu_vest|option_exercise|espp|gift|inheritance|transfer|corporate_action',
                    'source_transaction_id' => 'ref:transactions', 'closed_on' => 'd', 'wash_sale_disallowed' => 'm', 'source' => '~s',
                ],
                'list' => ['account_id', 'instrument_id', 'acquired_on', 'quantity', 'remaining_quantity', 'cost_basis', 'origin'],
            ],

            // ---------------- Assets & valuations ----------------
            'assets' => [
                'domain' => 'assets', 'label' => 'Assets', 'title' => 'name',
                'fields' => [
                    'name' => 's!', 'kind' => 'e:'.implode('|', Taxonomy::ASSET_KINDS).'!',
                    'description' => 't', 'serial_number' => 's', 'stored_at_property_id' => 'ref:properties', 'location' => 's', 'acquired_on' => 'd', 'cost' => 'm', 'currency' => 'cur',
                    'entity_id' => '~ref:legal_entities', 'liquidity' => 'e:daily|monthly|quarterly|restricted|illiquid', 'status' => 'e:owned|sold|gifted|lost',
                    'disposed_on' => 'd', 'disposal_amount' => 'm', 'unfunded_commitment' => 'm',
                    'make' => 's', 'model' => 's', 'model_year' => 'y', 'registration_state' => 's', 'registration_expires_on' => 'd',
                    'license_plate' => 's', 'registration_number' => 's', 'color' => 's', 'odometer' => 'i', 'odometer_as_of' => 'd', 'engine_hours' => 'i',
                    'length_ft' => 'pct', 'materials' => 's', 'dimensions' => 's', 'condition' => 's', 'quantity' => 'i',
                ],
                'list' => ['name', 'kind', 'make', 'model', 'model_year', 'acquired_on', 'cost', 'status'],
                'search' => ['name', 'serial_number', 'license_plate', 'registration_number'],
                'sensitive' => ['serial_number' => 'identity', 'location' => 'identity', 'license_plate' => 'identity', 'registration_number' => 'identity'],
                // Which attributes each kind tracks and what they're called (a vehicle's serial number is its VIN): see Taxonomy.
                'variants' => Taxonomy::ASSETS,
                'options' => ['registration_state' => 'us_states', 'color' => 'colors', 'condition' => 'conditions'],
            ],
            'asset_documents' => [
                'domain' => 'assets', 'label' => 'Key documents', 'title' => 'label', 'order' => ['expires_on', 'asc'], 'parent' => 'asset_id',
                'fields' => [
                    'asset_id' => 'ref:assets!', 'kind' => 'e:'.implode('|', array_keys(Taxonomy::ASSET_DOCUMENTS['kinds'])).'!', 'label' => 's', 'number' => 's',
                    'issuing_authority' => 's', 'issued_on' => 'd', 'expires_on' => 'd', 'renew_reminder_days' => 'i', 'status' => 'e:current|renewing|expired|lost|replaced',
                    'original_location' => 's', 'document_id' => 'ref:documents', 'details' => 'j', 'history' => '~j', 'notes' => 't',
                ],
                'list' => ['asset_id', 'kind', 'label', 'number', 'expires_on', 'status'],
                'sensitive' => ['number' => 'identity'],
                'casts' => ['number' => 'encrypted'],
                'variants' => Taxonomy::ASSET_DOCUMENTS,
            ],
            'valuations' => [
                'domain' => 'assets', 'label' => 'Valuations', 'order' => ['as_of', 'desc'],
                'fields' => [
                    'subject_type' => 'e:asset|property|account|entity|equity_grant!', 'subject_id' => 'poly!', 'purpose' => 'e:market|tax|replacement|estate|insurance',
                    'value' => 'm!', 'low' => 'm', 'high' => 'm', 'currency' => 'cur', 'as_of' => 'd!',
                    'method' => 'e:appraisal|licensed_feed|comps|owner_override|model|statement|409a|tender!', 'source' => 's', 'confidence' => 'pct',
                    'status' => '~s', 'rationale' => 't', 'evidence_document_id' => 'ref:documents',
                ],
                'list' => ['subject_type', 'subject_id', 'purpose', 'value', 'as_of', 'method', 'status'],
                'poly' => ['subject_id' => 'subject_type'],
            ],

            // ---------------- Compensation ----------------
            'employments' => [
                'domain' => 'compensation', 'label' => 'Employment', 'title' => 'employer_name',
                'fields' => [
                    'person_id' => 'ref:persons!', 'employer_name' => 's!', 'employer_entity_id' => 'ref:legal_entities', 'title' => 's',
                    'kind' => 'e:w2|advisor|contractor|board|owner|k1_partner', 'start_on' => 'd', 'end_on' => 'd', 'base_salary' => 'm', 'bonus_target_pct' => 'r',
                    'pay_frequency' => 'e:weekly|biweekly|semimonthly|monthly|annual', 'work_state' => 's', 'retirement_deferral_pct' => 'r',
                    'employer_match_pct' => 'r', 'currency' => 'cur',
                ],
                'list' => ['person_id', 'employer_name', 'title', 'kind', 'start_on', 'end_on', 'base_salary'],
                'options' => ['work_state' => 'us_states'],
            ],
            'employment_roles' => [
                'domain' => 'compensation', 'label' => 'Job history', 'title' => 'title', 'order' => ['effective_on', 'desc'], 'parent' => 'employment_id',
                'fields' => [
                    'employment_id' => 'ref:employments!', 'title' => 's!', 'level' => 's', 'department' => 's', 'effective_on' => 'd!', 'end_on' => 'd',
                    'base_salary' => 'm', 'bonus_target_pct' => 'r', 'change_reason' => 'e:hire|promotion|merit|market|transfer|role_change|other', 'notes' => 't',
                ],
                'list' => ['effective_on', 'title', 'level', 'base_salary', 'bonus_target_pct', 'change_reason'],
            ],
            'employment_benefits' => [
                'domain' => 'compensation', 'label' => 'Benefits', 'title' => 'name', 'parent' => 'employment_id',
                'fields' => [
                    'employment_id' => 'ref:employments!', 'kind' => 'e:health|dental|vision|hsa|fsa|dependent_care_fsa|retirement_plan|pension|espp|tuition|commuter|wellness|childcare|legal|pto|other!',
                    'name' => 's!', 'provider' => 's', 'coverage_level' => 'e:employee|employee_spouse|employee_children|family', 'employee_cost' => 'm', 'employer_cost' => 'm',
                    'cost_frequency' => 'e:per_paycheck|monthly|annual', 'amount' => 'm', 'amount_text' => 's', 'start_on' => 'd', 'end_on' => 'd', 'notes' => 't',
                ],
                'list' => ['kind', 'name', 'provider', 'coverage_level', 'employee_cost', 'employer_cost', 'cost_frequency'],
            ],
            'payroll_snapshots' => [
                'ref_filters' => ['supersedes_id' => ['employment_id' => 'employment_id']],
                'domain' => 'compensation', 'label' => 'Paychecks', 'order' => ['pay_date', 'desc'], 'parent' => 'employment_id',
                'fields' => [
                    'employment_id' => 'ref:employments!', 'person_id' => 'ref:persons!', 'pay_date' => 'd!', 'period_start' => 'd', 'period_end' => 'd',
                    'run_kind' => 'e:regular|off_cycle|bonus|correction|final|equity', 'status' => '~s', 'gross' => 'm!', 'net' => 'm',
                    'current' => 'j!', 'ytd' => 'j', 'checks' => '~j', 'document_id' => '~s', 'extraction_id' => '~s', 'supersedes_id' => 'ref:payroll_snapshots',
                    'approved_at' => '~dt', 'source' => '~s', 'value_state' => 'e:'.self::VALUE_STATES,
                ],
                'list' => ['pay_date', 'person_id', 'employment_id', 'run_kind', 'gross', 'net', 'status'],
                'date' => 'pay_date',
            ],
            'equity_grants' => [
                'ref_filters' => ['employment_id' => ['person_id' => 'person_id']],
                'domain' => 'compensation', 'label' => 'Equity grants', 'title' => 'company_name',
                'fields' => [
                    'person_id' => 'ref:persons!', 'employment_id' => 'ref:employments', 'company_name' => 's!', 'symbol' => 's',
                    'grant_type' => 'e:common_stock|iso|nso|rsu|psu|rsa|miu|profits_interest|espp|carry|sar|phantom!', 'grant_ref' => 's', 'grant_date' => 'd!',
                    'units' => 'q!', 'strike_price' => 'p', 'fmv_at_grant' => 'p', 'expiration_date' => 'd', 'vest_start_date' => 'd', 'vesting' => 'j',
                    'acceleration' => 'j', 'separation_terms' => 'j', 'settlement' => 'e:shares|cash|either', 'election_83b_deadline' => 'd',
                    'election_83b_filed' => 'b', 'lockup_until' => 'd', 'participation_threshold' => 'p', 'currency' => 'cur',
                    'status' => 'e:active|fully_vested|exercised|forfeited|expired|cancelled', 'document_id' => 'ref:documents',
                ],
                'list' => ['company_name', 'grant_type', 'grant_date', 'units', 'strike_price', 'expiration_date', 'status'],
            ],
            'equity_tranches' => [
                'domain' => 'compensation', 'label' => 'Vesting tranches', 'order' => ['vest_date', 'asc'], 'parent' => 'grant_id',
                'fields' => ['grant_id' => 'ref:equity_grants!', 'vest_date' => 'd!', 'units' => 'q!', 'condition' => 'e:time|performance|liquidity|double_trigger', 'status' => 'e:scheduled|vested|forfeited', 'units_exercised' => '~q', 'units_settled' => '~q', 'strike_price' => 'p'],
                'list' => ['grant_id', 'vest_date', 'units', 'strike_price', 'condition', 'status', 'units_exercised'],
            ],
            'equity_events' => [
                'ref_filters' => ['tranche_id' => ['grant_id' => 'grant_id'], 'payroll_snapshot_id' => ['person_id' => 'grant_id.person_id']],
                'domain' => 'compensation', 'label' => 'Equity events', 'order' => ['event_date', 'desc'], 'parent' => 'grant_id',
                'fields' => [
                    'grant_id' => 'ref:equity_grants!', 'tranche_id' => 'ref:equity_tranches', 'kind' => 'e:vest|exercise|settle|sell|sell_to_cover|forfeit|expire|disqualifying_disposition|qualifying_disposition|purchase!',
                    'event_date' => 'd!', 'units' => 'q!', 'fmv' => 'p', 'price' => 'p', 'units_withheld' => 'q', 'tax_withheld' => 'm', 'proceeds' => 'm',
                    'ordinary_income' => 'm', 'exercise_method' => 'e:cash|cashless|net|sell_to_cover|swap', 'payroll_snapshot_id' => 'ref:payroll_snapshots',
                    'transaction_id' => 'ref:transactions', 'lot_id' => 'ref:lots', 'reconciliation' => '~s', 'source' => '~s',
                ],
                'list' => ['event_date', 'grant_id', 'kind', 'units', 'fmv', 'ordinary_income', 'reconciliation'],
            ],
            'company_valuations' => [
                'domain' => 'compensation', 'label' => 'Company valuations', 'title' => 'company_name', 'order' => ['as_of', 'desc'],
                'fields' => ['company_name' => 's!', 'as_of' => 'd!', 'kind' => 'e:409a|preferred|tender|public|secondary|board!', 'price_per_share' => 'p!', 'fully_diluted_shares' => 'q', 'cap_table' => 'j', 'source' => 's'],
                'list' => ['company_name', 'as_of', 'kind', 'price_per_share'],
                'filters' => ['company_name'],
            ],
            'equity_exit_models' => [
                'domain' => 'compensation', 'label' => 'Exit value models', 'title' => 'company_name',
                'fields' => [
                    'company_name' => 's!', 'invested_capital' => 'm!', 'entry_share_price' => 'p!', 'net_debt' => 'm', 'arr' => 'm', 'arr_as_of' => 'd', 'arr_plan' => 'j',
                    'revenue_multiple' => 'q', 'ebitda' => 'm', 'ebitda_multiple' => 'q', 'company_value' => 'm', 'performance_hurdle_moic' => 'q', 'below_hurdle_vesting' => 'r', 'expected_exit_on' => 'd', 'notes' => 't',
                ],
                'list' => ['company_name', 'invested_capital', 'entry_share_price', 'company_value', 'arr', 'revenue_multiple', 'net_debt'],
                'filters' => ['company_name'],
            ],

            // ---------------- Tax ----------------
            'tax_units' => [
                'domain' => 'tax', 'label' => 'Tax units', 'title' => 'name', 'year' => 'tax_year', 'order' => ['tax_year', 'desc'],
                'fields' => [
                    'name' => 's!', 'tax_year' => 'y!', 'filing_status' => 'e:single|mfj|mfs|hoh|qss!', 'primary_person_id' => 'ref:persons!',
                    'spouse_person_id' => 'ref:persons', 'state' => 'e:NJ|NONE', 'residency_status' => 'e:resident|part_year|nonresident',
                    'part_year_from' => 'd', 'part_year_to' => 'd', 'notes' => 't',
                ],
                'list' => ['name', 'tax_year', 'filing_status', 'state', 'residency_status'],
            ],
            'tax_unit_dependents' => [
                'domain' => 'tax', 'label' => 'Dependents', 'parent' => 'tax_unit_id',
                'fields' => ['tax_unit_id' => 'ref:tax_units!', 'person_id' => 'ref:persons!', 'months_lived' => 'i', 'qualifies_ctc' => 'b', 'qualifies_odc' => 'b', 'full_time_student' => 'b'],
                'list' => ['tax_unit_id', 'person_id', 'qualifies_ctc', 'qualifies_odc'],
            ],
            'tax_residencies' => [
                'domain' => 'tax', 'label' => 'Tax residency',
                'fields' => ['person_id' => 'ref:persons!', 'jurisdiction' => 's!', 'status' => 'e:resident|part_year|nonresident|domiciliary!', 'effective_from' => 'd', 'effective_to' => 'd', 'evidence' => 't'],
                'suggest' => ['jurisdiction' => 'us_states'],
                'list' => ['person_id', 'jurisdiction', 'status', 'effective_from', 'effective_to'],
            ],
            'tax_documents' => [
                'ref_filters' => ['supersedes_id' => ['person_id' => 'person_id'], 'employment_id' => ['person_id' => 'person_id']],
                'domain' => 'tax', 'label' => 'Tax forms', 'year' => 'tax_year', 'order' => ['tax_year', 'desc'],
                'fields' => [
                    'tax_year' => 'y!', 'form' => 'e:W-2|W-2c|1099-B|1099-DIV|1099-INT|1099-NEC|1099-MISC|1099-R|1099-K|1098|1098-E|1098-T|K-1-1065|K-1-1120S|K-1-1041|SSA-1099|1095-A|5498|5498-SA|1099-SA|3921|3922|NJ-1099|other!',
                    'person_id' => 'ref:persons', 'entity_id' => 'ref:legal_entities', 'payer' => 's', 'boxes' => 'j!', 'status' => '~s', 'corrected' => 'b',
                    'supersedes_id' => 'ref:tax_documents', 'document_id' => 'ref:documents', 'source' => '~s', 'employment_id' => 'ref:employments',
                ],
                'list' => ['tax_year', 'form', 'person_id', 'payer', 'status', 'corrected'],
            ],
            'tax_inputs' => [
                'domain' => 'tax', 'label' => 'Tax inputs', 'parent' => 'tax_unit_id',
                'fields' => [
                    'tax_unit_id' => 'ref:tax_units!', 'key' => 's!', 'jurisdiction' => 'e:US|NJ', 'amount' => 'm', 'value' => 'j', 'person_id' => 'ref:persons',
                    'label' => 's', 'fact_refs' => 'j', 'source' => '~s', 'value_state' => 'e:'.self::VALUE_STATES, 'override_reason' => 't', 'override_expires_on' => 'd',
                ],
                'list' => ['tax_unit_id', 'key', 'jurisdiction', 'amount', 'value_state', 'label'],
            ],
            'tax_payments' => [
                'domain' => 'tax', 'label' => 'Tax payments', 'order' => ['due_on', 'asc'], 'parent' => 'tax_unit_id',
                'fields' => [
                    'tax_unit_id' => 'ref:tax_units!', 'jurisdiction' => 'e:US|NJ!', 'kind' => 'e:estimated|extension|balance_due|prior_year_overpayment',
                    'installment' => 'i', 'due_on' => 'd', 'paid_on' => 'd', 'amount' => 'm!', 'status' => 'e:planned|paid', 'source' => '~s',
                ],
                'list' => ['tax_unit_id', 'jurisdiction', 'kind', 'installment', 'due_on', 'paid_on', 'amount', 'status'],
            ],
            'deductible_items' => [
                'domain' => 'tax', 'label' => 'Deductible spending', 'readonly' => true, 'year' => 'tax_year', 'order' => ['posted_on', 'desc'],
                'fields' => ['tax_year' => '~y', 'bucket' => '~s', 'status' => '~s', 'posted_on' => '~d', 'amount' => '~m', 'amount_override' => '~m', 'merchant' => '~s', 'description' => '~s',
                    'source_category' => '~s', 'account_id' => '~s', 'notes' => '~t'],
                'list' => ['posted_on', 'bucket', 'merchant', 'amount', 'status'],
            ],
            'charitable_donations' => [
                'domain' => 'tax', 'label' => 'Donated goods', 'readonly' => true, 'title' => 'charity_name', 'year' => 'tax_year', 'order' => ['donated_on', 'desc'],
                'fields' => ['tax_year' => '~y', 'donated_on' => '~d', 'charity_name' => '~s', 'charity_address' => '~s', 'kind' => '~s', 'items' => '~j', 'total_value' => '~m',
                    'acknowledgment' => '~b', 'how_acquired' => '~s', 'acquired_on' => '~s', 'cost_basis' => '~m', 'appraisal' => '~b', 'receipt_document_id' => '~s', 'notes' => '~t'],
                'list' => ['donated_on', 'charity_name', 'total_value', 'acknowledgment'],
                'search' => ['charity_name'],
            ],
            'tax_carryforwards' => [
                'domain' => 'tax', 'label' => 'Carryforwards', 'parent' => 'tax_unit_id',
                'fields' => [
                    'tax_unit_id' => 'ref:tax_units!', 'jurisdiction' => 'e:US|NJ', 'kind' => 'e:capital_loss_st|capital_loss_lt|passive_loss|amt_credit|charitable|nol|section_179|investment_interest|qbi_loss|rental_280a_operating|rental_280a_depreciation!',
                    'origin_year' => 'y!', 'amount' => 'm!', 'expires_year' => 'y', 'person_id' => 'ref:persons', 'activity_ref' => 's', 'source' => '~s',
                ],
                'list' => ['tax_unit_id', 'jurisdiction', 'kind', 'origin_year', 'amount', 'expires_year'],
            ],
            'tax_runs' => [
                'domain' => 'tax', 'label' => 'Tax runs', 'readonly' => true, 'year' => 'tax_year', 'order' => ['created_at', 'desc'], 'parent' => 'tax_unit_id',
                'fields' => [
                    'tax_unit_id' => '~s', 'tax_year' => '~y', 'scenario' => '~s', 'kind' => '~s', 'status' => '~s', 'rule_packs' => '~j', 'engine_version' => '~s',
                    'input_hash' => '~s', 'summary' => '~j', 'issues' => '~j', 'reconciliation' => '~j', 'reviewer_name' => '~s', 'reviewed_at' => '~dt', 'immutable' => '~b', 'job_id' => '~s',
                ],
                'list' => ['tax_year', 'scenario', 'kind', 'status', 'created_at'],
                'heavy' => ['lines', 'trace', 'input_manifest'],
            ],
            'tax_strategies' => [
                'domain' => 'tax', 'label' => 'Tax strategies', 'title' => 'title', 'year' => 'tax_year', 'parent' => 'tax_unit_id',
                'fields' => [
                    'tax_unit_id' => 'ref:tax_units!', 'tax_year' => 'y!', 'kind' => 's!', 'title' => 's!', 'assumptions' => 'j', 'evidence_required' => 'j',
                    'authorities' => 'j', 'deadline' => 'd', 'impact' => '~j', 'baseline_run_id' => '~s', 'strategy_run_id' => '~s',
                    'status' => 'e:proposed|reviewing|accepted|declined|implemented', 'professional_feedback' => 't', 'requires_professional' => 'b',
                ],
                'list' => ['title', 'tax_year', 'kind', 'deadline', 'status'],
            ],

            // ---------------- Real estate ----------------
            'properties' => [
                'domain' => 'real_estate', 'label' => 'Properties', 'title' => 'name',
                'fields' => [
                    'name' => 's!', 'kind' => 'e:'.self::PROPERTY_KINDS.'!', 'address_line' => 's', 'city' => 's', 'state' => 's', 'postal_code' => 's', 'country' => 's',
                    'acquired_on' => 'd', 'purchase_price' => 'm', 'closing_costs' => 'm', 'land_value' => 'm', 'building_value' => 'm', 'placed_in_service_on' => 'd',
                    'recovery_years' => 'pct', 'depreciation_method' => 'e:SL-MM|none', 'prior_depreciation' => 'm', 'converted_to_rental_on' => 'd',
                    'fmv_at_conversion' => 'm', 'entity_id' => '~ref:legal_entities', 'status' => 'e:owned|under_contract|sold',
                    'normalized_address' => '~s', 'county' => 's', 'municipality' => 's', 'mun_code' => 's', 'block' => 's', 'lot' => 's', 'qualifier' => 's',
                    'parcel_pin' => 's', 'latitude' => 'p', 'longitude' => 'p', 'property_class' => 's', 'year_built' => 'y', 'living_area_sqft' => 'i',
                    'lot_acres' => 'pct', 'assessed_land' => 'm', 'assessed_improvement' => 'm', 'assessed_total' => 'm', 'annual_property_tax' => 'm',
                    'deed_book' => 's', 'deed_page' => 's', 'deed_date' => 'd', 'last_sale_price' => 'm', 'records_source' => '~s',
                    'records_refreshed_at' => '~dt', 'address_verified_at' => '~dt',
                    'tax_portal_url' => 's', 'tax_portal_synced_at' => '~dt', 'tax_portal_status' => '~s', 'tax_portal_error' => '~s',
                    'tax_portal_interval_hours' => '~i', 'tax_portal_at' => '~s', 'tax_portal_paused' => '~b', 'tax_portal_next_at' => '~dt',
                    'rental_allocation_method' => 'e:irs|bolton', 'active_participation' => 'b', 'material_participation' => 'b',
                    'flood_zone' => 's', 'flood_risk' => 'e:high|moderate|minimal',
                ],
                'list' => ['name', 'kind', 'city', 'state', 'block', 'lot', 'acquired_on', 'purchase_price', 'status'],
                'search' => ['name', 'city', 'block', 'parcel_pin'],
                'patterns' => ['tax_portal_url' => '/^https:\/\/wipp\.edmundsgovtech\.cloud\/view\/wippTaxes\/\d{1,12}\/?\?wippId=\d{1,8}$/', 'flood_zone' => '/^[A-Za-z0-9 .]{1,16}$/'],
                'sensitive' => ['address_line' => 'identity', 'normalized_address' => 'identity', 'latitude' => 'identity', 'longitude' => 'identity'],
                'options' => ['state' => 'us_states', 'country' => 'countries'],
            ],
            'property_documents' => [
                'domain' => 'real_estate', 'label' => 'Key documents', 'title' => 'label', 'order' => ['issued_on', 'desc'], 'parent' => 'property_id',
                'fields' => [
                    'property_id' => 'ref:properties!', 'kind' => 'e:'.implode('|', array_keys(Taxonomy::PROPERTY_DOCUMENTS['kinds'])).'!', 'label' => 's', 'number' => 's',
                    'issuing_authority' => 's', 'issued_on' => 'd', 'expires_on' => 'd', 'renew_reminder_days' => 'i', 'status' => 'e:current|renewing|expired|lost|replaced',
                    'original_location' => 's', 'document_id' => 'ref:documents', 'details' => 'j', 'history' => '~j', 'notes' => 't',
                ],
                'list' => ['property_id', 'kind', 'label', 'issued_on', 'expires_on', 'status'],
                'variants' => Taxonomy::PROPERTY_DOCUMENTS,
            ],
            'property_scenarios' => [
                'domain' => 'real_estate', 'label' => 'Purchase scenarios', 'title' => 'name', 'order' => ['updated_at', 'desc'],
                'fields' => [
                    'name' => 's!', 'status' => 'e:exploring|offer|under_contract|passed|purchased', 'use' => 'e:personal|second_home|long_term_rental|short_term_rental|mixed',
                    'price' => 'm', 'address_line' => 's', 'city' => 's', 'state' => 's', 'postal_code' => 's', 'normalized_address' => '~s', 'county' => 's', 'municipality' => 's',
                    'mun_code' => 's', 'block' => 's', 'lot' => 's', 'qualifier' => 's', 'parcel_pin' => 's', 'latitude' => 'p', 'longitude' => 'p', 'property_class' => 's',
                    'year_built' => 'y', 'living_area_sqft' => 'i', 'bedrooms' => 'pct', 'bathrooms' => 'pct', 'lot_acres' => 'pct', 'assessed_land' => 'm',
                    'assessed_improvement' => 'm', 'assessed_total' => 'm', 'annual_property_tax' => 'm', 'last_sale_price' => 'm', 'last_sale_date' => 'd',
                    'estimated_value' => 'm', 'estimate_source' => 's', 'listing_url' => 's', 'records_source' => '~s', 'records_refreshed_at' => '~dt',
                    'assumptions' => 'j', 'property_id' => '~ref:properties', 'notes' => 't',
                ],
                'list' => ['name', 'status', 'use', 'price', 'city', 'state'],
                'search' => ['name', 'city', 'block'],
                'patterns' => ['listing_url' => '/^https:\/\/[^\s]{4,490}$/'],
                'sensitive' => ['address_line' => 'identity', 'normalized_address' => 'identity', 'latitude' => 'identity', 'longitude' => 'identity'],
                'options' => ['state' => 'us_states'],
            ],
            'property_lookups' => [
                'domain' => 'real_estate', 'label' => 'Public record lookups', 'readonly' => true, 'order' => ['created_at', 'desc'], 'parent' => 'property_id',
                'fields' => ['property_id' => '~s', 'query' => '~s', 'sources' => '~j', 'result' => '~j', 'selected_pin' => '~s'],
                'list' => ['query', 'selected_pin', 'created_at'],
                'sensitive' => ['query' => 'identity', 'result' => 'identity'],
            ],
            'property_tax_years' => [
                'domain' => 'real_estate', 'label' => 'Assessments & property tax', 'order' => ['tax_year', 'desc'], 'parent' => 'property_id',
                'fields' => [
                    'property_id' => 'ref:properties!', 'tax_year' => 'y!', 'assessed_land' => 'm', 'assessed_improvement' => 'm', 'assessed_total' => 'm',
                    'exemptions' => 'm', 'tax_amount' => 'm', 'property_class' => 's', 'source' => '~s', 'as_of' => 'd', 'notes' => 't',
                ],
                'list' => ['tax_year', 'assessed_land', 'assessed_improvement', 'assessed_total', 'tax_amount', 'source'],
            ],
            'property_tax_installments' => [
                'domain' => 'real_estate', 'label' => 'Property tax installments', 'order' => ['due_on', 'desc'], 'parent' => 'property_id',
                'fields' => [
                    'property_id' => 'ref:properties!', 'tax_year' => 'y!', 'quarter' => 'i!', 'due_on' => 'd!', 'amount' => 'm',
                    'status' => 'e:projected|billed|paid|appealed|waived', 'paid_on' => '~d', 'paid_amount' => '~m', 'expense_id' => '~s', 'source' => '~s', 'notes' => 't',
                    'bank_paid_on' => '~d', 'bank_amount' => '~m', 'bank_payee' => '~s',
                ],
                'list' => ['tax_year', 'quarter', 'due_on', 'amount', 'status', 'paid_on', 'paid_amount'],
                'filters' => ['tax_year'],
                'date' => 'due_on',
            ],
            'recorded_instruments' => [
                'domain' => 'real_estate', 'label' => 'Recorded documents', 'order' => ['recorded_on', 'desc'], 'parent' => 'property_id',
                'fields' => [
                    'property_id' => 'ref:properties!', 'kind' => 'e:deed|mortgage|mortgage_satisfaction|assignment|lien|lien_release|easement|lis_pendens|survey|other!',
                    'recorded_on' => 'd', 'book' => 's', 'page' => 's', 'instrument_number' => 's', 'grantor' => 't', 'grantee' => 't', 'consideration' => 'm',
                    'county' => 's', 'source' => '~s', 'document_id' => 'ref:documents', 'liability_id' => 'ref:liabilities', 'notes' => 't',
                ],
                'list' => ['kind', 'recorded_on', 'book', 'page', 'instrument_number', 'consideration', 'document_id', 'source'],
                'sensitive' => ['grantor' => 'identity', 'grantee' => 'identity'],
                'patterns' => ['book' => '/^[A-Za-z0-9-]{1,16}$/', 'page' => '/^[A-Za-z0-9-]{1,16}$/'],
            ],
            'property_stays' => [
                'domain' => 'real_estate', 'label' => 'Stays & bookings', 'order' => ['check_in', 'desc'], 'parent' => 'property_id',
                'fields' => [
                    'property_id' => 'ref:properties!', 'check_in' => 'd!', 'check_out' => 'd!',
                    'kind' => 'e:guest|personal|owner_maintenance|family_free|family_fair_rent|family_main_home|below_fair_rent|donated|blocked!', 'gross_rent' => 'm', 'cleaning_fee' => 'm',
                    'platform_fee' => 'm', 'taxes_collected' => 'm', 'payout' => 'm', 'refund' => 'm', 'cancelled' => 'b', 'channel' => 's', 'source' => '~s',
                    'damage_recovery' => 'm', 'external_id' => '~s',
                ],
                'list' => ['property_id', 'check_in', 'check_out', 'kind', 'gross_rent', 'payout', 'cancelled'],
                'date' => 'check_in',
            ],
            'property_use_logs' => [
                'domain' => 'real_estate', 'label' => 'Use & participation log', 'order' => ['log_date', 'desc'], 'parent' => 'property_id',
                'fields' => [
                    'property_id' => 'ref:properties!', 'log_date' => 'd!', 'kind' => 'e:rental|personal|maintenance|available|vacant|management!', 'hours' => 'pct',
                    'participant_person_id' => 'ref:persons', 'activity' => 's', 'evidence_document_id' => 'ref:documents',
                ],
                'list' => ['property_id', 'log_date', 'kind', 'hours', 'participant_person_id', 'activity'],
                'date' => 'log_date',
            ],
            'property_improvements' => [
                'domain' => 'real_estate', 'label' => 'Depreciable assets', 'parent' => 'property_id', 'order' => ['placed_in_service_on', 'asc'],
                'fields' => ['property_id' => 'ref:properties!', 'description' => 's!', 'project' => 's', 'contractor_id' => 'ref:contacts', 'placed_in_service_on' => 'd!', 'cost' => 'm!', 'recovery_years' => 'pct',
                    'method' => 'e:SL-MM|SL|200DB|150DB|fixed', 'kind' => 'e:building|land_improvement|personal_property', 'bonus_eligible' => 'b', 'bonus_pct' => 'r',
                    'section_179' => 'm', 'prior_depreciation' => 'm', 'annual_amount' => 'm', 'disposed_on' => 'd', 'depreciate' => 'b', 'notes' => 't'],
                'list' => ['property_id', 'description', 'project', 'contractor_id', 'kind', 'placed_in_service_on', 'cost', 'recovery_years', 'method'],
            ],
            'property_expenses' => [
                'ref_filters' => ['improvement_id' => ['property_id' => 'property_id']],
                'domain' => 'real_estate', 'label' => 'Property expenses', 'order' => ['incurred_on', 'desc'], 'parent' => 'property_id',
                'fields' => [
                    'property_id' => 'ref:properties!', 'incurred_on' => 'd!', 'category' => 'e:mortgage_interest|property_tax|insurance|repairs|maintenance|utilities|cleaning|cleaning_turnover|management|supplies|hoa|advertising|travel|legal_professional|platform_fees|casualty|other!',
                    'amount' => 'm!', 'treatment' => 'e:expense|improvement|undetermined|loan_payment', 'improvement_id' => 'ref:property_improvements', 'transaction_id' => 'ref:transactions', 'notes' => 's', 'source' => '~s',
                    'external_id' => '~s',
                ],
                'list' => ['property_id', 'incurred_on', 'category', 'amount', 'treatment'],
                'date' => 'incurred_on',
            ],
            // Mechanical systems, appliances and fixtures in a home; per-kind life, service and cost defaults come from Taxonomy.
            'home_systems' => [
                'ref_filters' => ['improvement_id' => ['property_id' => 'property_id'], 'replaces_id' => ['property_id' => 'property_id']],
                'domain' => 'real_estate', 'label' => 'Systems & fixtures', 'title' => 'name', 'parent' => 'property_id', 'order' => ['name', 'asc'],
                'fields' => [
                    'property_id' => 'ref:properties!', 'kind' => 'e:'.implode('|', Taxonomy::homeSystemKinds()).'!', 'name' => 's!', 'category' => '~s', 'location' => 's',
                    'manufacturer' => 's', 'model' => 's', 'serial_number' => 's', 'capacity' => 's', 'fuel' => 'e:natural_gas|propane|electric|oil|wood|solar|dual_fuel',
                    'installation' => 'e:built_in|freestanding',
                    'origin' => 'e:came_with_home|improvement|replacement|purchase', 'installed_on' => 'd', 'install_date_estimated' => 'b',
                    'improvement_id' => 'ref:property_improvements', 'replaces_id' => 'ref:home_systems', 'installer_id' => 'ref:contacts', 'purchase_cost' => 'm',
                    'quality_tier' => 'e:standard|premium|luxury', 'expected_life_years' => 'pct', 'service_interval_months' => 'i',
                    'coverage_class' => 'e:'.implode('|', array_keys(Taxonomy::COVERAGE_CLASSES)), 'replacement_cost' => 'm', 'replacement_cost_as_of' => 'd',
                    'replacement_cost_method' => 'e:quote|receipt|ai_research|appraisal|owner', 'replacement_cost_note' => 't',
                    'condition' => 'e:excellent|good|fair|poor|failed', 'status' => 'e:in_service|needs_repair|replaced|removed', 'removed_on' => 'd', 'notes' => 't',
                ],
                'list' => ['name', 'kind', 'location', 'manufacturer', 'installed_on', 'status'],
                'search' => ['name', 'manufacturer', 'model', 'location'],
                'variants' => Taxonomy::homeSystems(),
            ],
            'home_system_warranties' => [
                'domain' => 'real_estate', 'label' => 'Warranties', 'title' => 'provider', 'parent' => 'system_id', 'order' => ['ends_on', 'asc'],
                'fields' => [
                    'system_id' => 'ref:home_systems!', 'kind' => 'e:manufacturer|extended|installer|home_warranty|service_plan!', 'coverage' => 'e:parts|labor|parts_and_labor|unit_replacement|component',
                    'covers' => 's', 'provider' => 's!', 'provider_id' => 'ref:contacts', 'starts_on' => 'd!', 'ends_on' => 'd', 'registered' => 'b', 'registration_number' => 's',
                    'claim_contact' => 's', 'cost' => 'm', 'transferable' => 'b', 'document_id' => 'ref:documents', 'notes' => 't',
                ],
                'list' => ['system_id', 'kind', 'coverage', 'provider', 'starts_on', 'ends_on'],
                'date' => 'ends_on',
            ],
            'home_system_services' => [
                'ref_filters' => ['warranty_id' => ['system_id' => 'system_id'], 'expense_id' => ['property_id' => 'system_id.property_id']],
                'domain' => 'real_estate', 'label' => 'Service history', 'title' => 'summary', 'parent' => 'system_id', 'order' => ['service_on', 'desc'],
                'fields' => [
                    'system_id' => 'ref:home_systems!', 'service_on' => 'd!', 'kind' => 'e:maintenance|repair|inspection|replacement|recall|installation!', 'summary' => 's!',
                    'parts' => 's', 'provider_id' => 'ref:contacts', 'cost' => 'm', 'paid_by' => 'e:out_of_pocket|warranty|home_warranty|insurance|split|no_charge',
                    'out_of_pocket' => 'm', 'warranty_id' => 'ref:home_system_warranties', 'next_due_on' => 'd', 'document_id' => 'ref:documents',
                    'expense_id' => 'ref:property_expenses', 'notes' => 't',
                ],
                'list' => ['service_on', 'system_id', 'kind', 'summary', 'cost', 'paid_by', 'out_of_pocket'],
                'date' => 'service_on',
            ],

            // ---------------- Debt ----------------
            'liabilities' => [
                'domain' => 'debt', 'label' => 'Debts', 'title' => 'name',
                'fields' => [
                    'name' => 's!', 'kind' => 'e:mortgage|heloc|auto|boat|credit_card|personal_loc|student|business|intrafamily_note|policy_loan|margin|guarantee|contingent|other!',
                    'lender' => 's', 'account_id' => 'ref:accounts', 'currency' => 'cur', 'original_principal' => 'm', 'current_balance' => 'm', 'balance_as_of' => 'd',
                    'interest_rate' => 'r', 'rate_type' => 'e:fixed|arm|variable|interest_only', 'rate_index' => 's', 'rate_margin' => 'r', 'rate_caps' => 'j',
                    'rate_reset_months' => 'i', 'next_reset_on' => 'd', 'compounding' => 'e:monthly|daily_actual_365|daily_actual_360|simple',
                    'term_months' => 'i', 'origination_on' => 'd', 'first_payment_on' => 'd', 'payment_amount' => 'm', 'payment_frequency' => 'e:monthly|biweekly|quarterly|annual|interest_only|none',
                    'escrow_amount' => 'm', 'maturity_on' => 'd', 'balloon_amount' => 'm', 'credit_limit' => 'm', 'collateral_type' => 'e:property|asset|account|policy|none',
                    'collateral_id' => 'poly', 'recourse' => 'b', 'contingent' => 'b', 'deductible_interest_kind' => 'e:qualified_residence|investment|business|rental|student|personal|none',
                    'prepayment_terms' => 't', 'status' => 'e:active|paid_off|defaulted|refinanced', 'interest_ytd' => 'm', 'interest_ytd_as_of' => 'd',
                    'payment_day' => 'i', 'payee' => 's',
                ],
                'list' => ['name', 'kind', 'lender', 'current_balance', 'interest_rate', 'payment_amount', 'collateral_type', 'collateral_id', 'status'],
                'poly' => ['collateral_id' => 'collateral_type'],
                // Read from the linked account's latest balance instead of being typed; required only without an account.
                'derived_from' => ['current_balance' => 'account_id', 'balance_as_of' => 'account_id'],
                'required_without' => ['current_balance' => 'account_id'],
            ],
            'liability_payments' => [
                'domain' => 'debt', 'label' => 'Debt payments', 'order' => ['paid_on', 'desc'], 'parent' => 'liability_id',
                'fields' => ['liability_id' => 'ref:liabilities!', 'paid_on' => 'd!', 'total' => 'm!', 'principal' => 'm', 'interest' => 'm', 'escrow' => 'm', 'fees' => 'm', 'transaction_id' => 'ref:transactions', 'source' => '~s'],
                'list' => ['liability_id', 'paid_on', 'total', 'principal', 'interest', 'escrow'],
                'date' => 'paid_on',
            ],

            // ---------------- Insurance ----------------
            'insurance_policies' => [
                'domain' => 'insurance', 'label' => 'Insurance policies', 'title' => 'name',
                'fields' => [
                    'name' => 's!', 'kind' => 'e:'.self::POLICY_KINDS.'!', 'carrier' => 's', 'agent' => 's', 'policy_number_last4' => 's',
                    'owner_type' => 'e:person|entity', 'owner_id' => 'poly', 'insured' => 'j', 'term_start' => 'd', 'term_end' => 'd', 'premium' => 'm',
                    'premium_frequency' => 'e:annual|semiannual|quarterly|monthly|single', 'deductible' => 'm', 'face_amount' => 'm', 'cash_value' => 'm',
                    'cash_value_as_of' => 'd', 'loan_balance' => 'm', 'surrender_charge' => 'm', 'cost_basis' => 'm', 'required_underlying_auto' => 'm',
                    'required_underlying_home' => 'm', 'carrier_rating' => 's', 'carrier_rating_source' => 's', 'retroactive_date' => 'd', 'tail_terms' => 's',
                    'status' => 'e:active|lapsed|cancelled|expired|quoted', 'document_id' => 'ref:documents', 'extended_term_end' => 'd', 'employer_sponsored' => 'b', 'employment_id' => 'ref:employments', 'account_id' => 'ref:accounts', 'notes' => 't',
                    'credited_rate' => 'r', 'guaranteed_rate' => 'r', 'premium_load_pct' => 'r', 'monthly_policy_fee' => 'm', 'monthly_coi' => 'm', 'coi_growth' => 'r',
                    'surrender_charge_ends' => 'd', 'rop_anniversaries' => 'j', 'lapse_protection_to_age' => 'i',
                ],
                'list' => ['name', 'kind', 'carrier', 'term_end', 'premium', 'face_amount', 'status'],
                'poly' => ['owner_id' => 'owner_type'],
                'patterns' => ['carrier_rating' => '/^.{1,16}$/u'],
            ],
            'policy_coverages' => [
                'domain' => 'insurance', 'label' => 'Coverages', 'title' => 'coverage', 'parent' => 'policy_id',
                'fields' => [
                    'policy_id' => 'ref:insurance_policies!', 'coverage' => 's!', 'line_kind' => 'e:coverage|deductible|fee|tax|credit|endorsement', 'limit_amount' => 'm', 'limit_text' => 's',
                    'sublimit' => 'm', 'deductible' => 'm', 'attachment_point' => 'm', 'premium' => 'm',
                    'valuation_basis' => 'e:RC|ACV|agreed|stated', 'subject_type' => 'e:property|asset|person|entity|vehicle', 'subject_id' => 'poly', 'exclusions' => 'j',
                    'endorsements' => 'j', 'waiting_period_days' => 'i', 'evidence_locator' => 's',
                ],
                'list' => ['policy_id', 'coverage', 'subject_type', 'subject_id', 'limit_amount', 'deductible', 'premium', 'valuation_basis'],
                'poly' => ['subject_id' => 'subject_type'],
            ],
            'policy_premiums' => [
                'domain' => 'insurance', 'label' => 'Premium history', 'order' => ['period_year', 'desc'], 'parent' => 'policy_id',
                'fields' => ['policy_id' => 'ref:insurance_policies!', 'period_year' => 'y!', 'amount' => 'm!', 'notes' => 's'],
                'list' => ['policy_id', 'period_year', 'amount', 'notes'],
            ],
            'policy_values' => [
                'domain' => 'insurance', 'label' => 'Cash value history', 'order' => ['as_of', 'desc'], 'parent' => 'policy_id', 'date' => 'as_of',
                'fields' => ['policy_id' => 'ref:insurance_policies!', 'as_of' => 'd!', 'cash_value' => 'm!', 'surrender_value' => 'm', 'loan_balance' => 'm', 'death_benefit' => 'm', 'notes' => 's'],
                'list' => ['as_of', 'cash_value', 'surrender_value', 'loan_balance', 'death_benefit', 'notes'],
            ],
            'insurance_claims' => [
                'domain' => 'insurance', 'label' => 'Claims', 'title' => 'description', 'order' => ['loss_date', 'desc'], 'parent' => 'policy_id',
                'fields' => [
                    'policy_id' => 'ref:insurance_policies!', 'loss_date' => 'd!', 'description' => 's!', 'cause' => 'e:'.self::CLAIM_CAUSES, 'claim_number' => 's',
                    'stage' => 'e:'.self::CLAIM_STAGES, 'status' => '~s', 'property_id' => 'ref:properties', 'asset_id' => 'ref:assets', 'reported_on' => 'd',
                    'estimated_loss' => 'm', 'deductible' => 'm', 'deductible_basis' => 'e:all_other_perils|wind_hail|hurricane|named_storm|flood|theft|other',
                    'paid_amount' => '~m', 'adjuster' => 's', 'adjuster_contact' => 's', 'public_adjuster' => 's', 'public_adjuster_id' => 'ref:contacts',
                    'public_adjuster_fee_pct' => 'pct', 'closed_on' => 'd', 'notes' => 't',
                ],
                'list' => ['loss_date', 'description', 'policy_id', 'stage', 'estimated_loss', 'paid_amount'],
            ],
            'claim_events' => [
                'domain' => 'insurance', 'label' => 'Claim timeline', 'title' => 'title', 'parent' => 'claim_id', 'order' => ['occurred_on', 'desc'], 'date' => 'occurred_on',
                'fields' => ['claim_id' => 'ref:insurance_claims!', 'stage' => 'e:'.self::CLAIM_STAGES.'|note!', 'occurred_on' => 'd!', 'title' => 's!', 'notes' => 't'],
                'list' => ['occurred_on', 'stage', 'title'],
            ],
            'claim_quotes' => [
                'domain' => 'insurance', 'label' => 'Contractor quotes', 'title' => 'contractor', 'parent' => 'claim_id', 'order' => ['quoted_on', 'desc'],
                'fields' => [
                    'claim_id' => 'ref:insurance_claims!', 'contractor' => 's!', 'contractor_id' => 'ref:contacts',
                    'trade' => 'e:general|roofing|siding|fencing|drywall|painting|flooring|plumbing|electrical|hvac|mitigation|mold|carpentry|landscaping|auto_body|other',
                    'quoted_on' => 'd', 'subtotal' => 'm', 'tax' => 'm', 'total' => 'm!', 'status' => 'e:requested|received|submitted|approved|selected|declined|superseded',
                    'scope' => 't', 'exclusions' => 't', 'document_id' => 'ref:documents', 'notes' => 't',
                ],
                'list' => ['contractor', 'trade', 'quoted_on', 'total', 'status'],
            ],
            'claim_items' => [
                'domain' => 'insurance', 'label' => 'Claim breakdown', 'title' => 'description', 'parent' => 'claim_id',
                'ref_filters' => ['quote_id' => ['claim_id' => 'claim_id'], 'coverage_id' => ['policy_id' => 'claim_id.policy_id']],
                'fields' => [
                    'claim_id' => 'ref:insurance_claims!', 'quote_id' => 'ref:claim_quotes', 'coverage_id' => 'ref:policy_coverages',
                    'category' => 'e:dwelling|other_structures|personal_property|loss_of_use|mitigation|debris_removal|code_upgrade|mold|fees|other!',
                    'description' => 's!', 'claimed_amount' => 'm!', 'approved_amount' => 'm', 'depreciation' => 'm',
                    'decision' => 'e:pending|covered|partial|not_covered|withdrawn', 'reason' => 't',
                ],
                'list' => ['category', 'description', 'claimed_amount', 'approved_amount', 'depreciation', 'decision'],
            ],
            'claim_payments' => [
                'domain' => 'insurance', 'label' => 'Claim payments', 'parent' => 'claim_id', 'order' => ['paid_on', 'desc'], 'date' => 'paid_on',
                'fields' => [
                    'claim_id' => 'ref:insurance_claims!', 'paid_on' => 'd!', 'kind' => 'e:advance|acv|depreciation|supplement|final|public_adjuster_fee|other!', 'amount' => 'm!',
                    'payer' => 's', 'payee' => 's', 'reference' => 's', 'document_id' => 'ref:documents', 'notes' => 't',
                ],
                'list' => ['paid_on', 'kind', 'amount', 'payer', 'payee'],
            ],
            'insurance_shopping_cases' => [
                'domain' => 'insurance', 'label' => 'Insurance shopping', 'title' => 'name',
                'fields' => ['name' => 's!', 'policy_id' => 'ref:insurance_policies', 'need' => 'e:renewal|new_coverage|gap|rate_review!', 'baseline' => 'j', 'status' => 'e:open|quoting|decided|closed', 'decision' => 't'],
                'list' => ['name', 'need', 'policy_id', 'status'],
            ],
            'insurance_quotes' => [
                'domain' => 'insurance', 'label' => 'Quotes', 'title' => 'carrier', 'parent' => 'case_id',
                'fields' => ['case_id' => 'ref:insurance_shopping_cases!', 'carrier' => 's!', 'premium' => 'm!', 'term_start' => 'd', 'limits' => 'j', 'deductibles' => 'j', 'endorsements' => 'j', 'exclusions' => 'j', 'carrier_rating' => 's', 'notes' => 't'],
                'list' => ['case_id', 'carrier', 'premium', 'term_start', 'carrier_rating'],
            ],

            // ---------------- Planning ----------------
            'plans' => [
                'domain' => 'planning', 'label' => 'Plans', 'title' => 'name',
                'fields' => [
                    'name' => 's!', 'kind' => 'e:individual|joint|branch|consolidated', 'participant_person_ids' => 'j!', 'start_year' => 'y!', 'horizon_year' => 'y!',
                    'status' => 'e:draft|published|archived', 'is_template' => 'b',
                ],
                'list' => ['name', 'kind', 'start_year', 'horizon_year', 'status'],
            ],
            'plan_scenarios' => [
                'ref_filters' => ['parent_id' => ['plan_id' => 'plan_id']],
                'domain' => 'planning', 'label' => 'Scenarios', 'title' => 'name', 'parent' => 'plan_id',
                'fields' => [
                    'plan_id' => 'ref:plans!', 'parent_id' => 'ref:plan_scenarios', 'name' => 's!', 'is_baseline' => 'b', 'assumptions' => 'j!', 'events' => 'j',
                    'strategy' => 'j', 'people' => 'j', 'status' => 'e:draft|published',
                ],
                'list' => ['plan_id', 'name', 'is_baseline', 'status', 'updated_at'],
            ],
            'plan_runs' => [
                'domain' => 'planning', 'label' => 'Plan runs', 'readonly' => true, 'order' => ['created_at', 'desc'], 'parent' => 'scenario_id',
                'fields' => ['scenario_id' => '~s', 'kind' => '~s', 'status' => '~s', 'seed' => '~i', 'paths' => '~i', 'engine_version' => '~s', 'input_hash' => '~s', 'summary' => '~j', 'issues' => '~j', 'job_id' => '~s'],
                'list' => ['scenario_id', 'kind', 'status', 'paths', 'created_at'],
                'heavy' => ['years', 'input_manifest'],
            ],
            'forecast_scenarios' => [
                'domain' => 'planning', 'label' => 'Forecast scenarios', 'title' => 'name', 'order' => ['created_at', 'asc'],
                'fields' => ['name' => 's!', 'is_primary' => 'b', 'config' => 'j!', 'notes' => 't'],
                'list' => ['name', 'is_primary', 'config', 'updated_at'],
            ],
            'ss_profiles' => [
                'domain' => 'planning', 'label' => 'Social Security records', 'title' => 'person_id', 'parent' => 'person_id',
                'fields' => [
                    'person_id' => 'ref:persons!', 'earnings' => 'j', 'statement_date' => 'd', 'statement_pia' => 'm', 'future_earnings' => 'm',
                    'source' => 'e:ssa_statement|w2|manual', 'notes' => 't',
                ],
                'list' => ['person_id', 'source', 'statement_date', 'statement_pia'],
            ],
            'college_plans' => [
                'domain' => 'planning', 'label' => 'College plans', 'title' => 'person_id', 'parent' => 'person_id',
                'fields' => [
                    'person_id' => 'ref:persons!', 'start_year' => 'y!', 'years' => 'i', 'school_type' => 'e:in_state_public|out_of_state_public|private|custom',
                    'annual_cost' => 'm', 'cost_inflation' => 'r', 'expected_aid' => 'm', 'return_rate' => 'r', 'monthly_contribution' => 'm', 'coverage_goal' => 'r', 'notes' => 't',
                ],
                'list' => ['person_id', 'start_year', 'school_type', 'annual_cost', 'monthly_contribution'],
            ],

            // ---------------- Vault & workflow ----------------
            'documents' => [
                'domain' => 'vault', 'label' => 'Documents', 'title' => 'title', 'order' => ['created_at', 'desc'],
                'fields' => [
                    'title' => 's!', 'doc_type' => 'e:statement|paystub|w2|1099|k1|tax_return|tax_form|receipt|invoice|contract|deed|title|registration|inspection|certificate|license|permit|survey|appraisal|policy|declarations|will|trust|poa|directive|id|insurance_card|warranty|manual|photo|import_file|report|correspondence|other',
                    'status' => '~s', 'tax_year' => 'y', 'current_version_id' => '~s', 'retention_policy' => 'e:indefinite|7y|10y|until_superseded|custom',
                    'retain_until' => 'd', 'legal_hold' => '~b', 'original_location' => 's', 'tags' => 'j', 'origin' => '~s', 'rejection_reason' => '~t',
                ],
                'list' => ['title', 'doc_type', 'status', 'tax_year', 'created_at'],
                'search' => ['title'],
                'no_create' => true,
                // Email attachments wait in Imports › Email until filed.
                'hide_flags' => ['inbox_pending'],
                'variants' => Taxonomy::VAULT_DOCUMENTS,
            ],
            'document_links' => [
                'domain' => 'vault', 'label' => 'Linked documents', 'parent' => 'document_id',
                'fields' => ['document_id' => 'ref:documents!', 'subject_type' => 'e:person|entity|account|property|asset|policy|employment|vehicle|liability|improvement|home_system|claim!', 'subject_id' => 'poly!', 'role' => 's'],
                'list' => ['document_id', 'subject_type', 'subject_id', 'role'],
                'poly' => ['subject_id' => 'subject_type'],
            ],
            'document_extractions' => [
                'domain' => 'vault', 'label' => 'Extractions', 'readonly' => true, 'order' => ['created_at', 'desc'], 'parent' => 'document_id',
                'fields' => ['document_id' => '~s', 'version_id' => '~s', 'schema' => '~s', 'schema_version' => '~i', 'engine' => '~s', 'model' => '~s', 'status' => '~s', 'fields' => '~j', 'checks' => '~j', 'overrides' => '~j', 'target_type' => '~s', 'target_id' => '~s', 'approved_at' => '~dt', 'client_provenance' => '~s'],
                'list' => ['document_id', 'schema', 'engine', 'status', 'created_at'],
            ],
            'review_items' => [
                'domain' => 'dynamic', 'label' => 'Decisions to review', 'title' => 'title', 'readonly' => true, 'order' => ['created_at', 'desc'],
                'fields' => ['domain' => '~s', 'kind' => '~s', 'subject_type' => '~s', 'subject_id' => '~s', 'title' => '~s', 'reason' => '~t', 'evidence' => '~j', 'severity' => '~s', 'status' => '~s', 'due_on' => '~d', 'resolution' => '~j', 'resolved_at' => '~dt'],
                'list' => ['title', 'kind', 'severity', 'status', 'due_on', 'created_at'],
                'filters' => ['status', 'kind', 'domain'],
            ],
            'report_manifests' => [
                'domain' => 'reports', 'label' => 'Reports', 'title' => 'title', 'readonly' => true, 'order' => ['created_at', 'desc'],
                'fields' => ['kind' => '~s', 'title' => '~s', 'params' => '~j', 'as_of' => '~d', 'currency' => '~s', 'run_ids' => '~j', 'source_scope' => '~j', 'redactions' => '~j', 'status' => '~s', 'document_id' => '~s', 'pdf_document_id' => '~s', 'sha256' => '~s', 'job_id' => '~s'],
                'list' => ['title', 'kind', 'as_of', 'status', 'created_at'],
            ],
        ];
    }

    /** Parse a field DSL string. */
    public static function field(string $spec): array
    {
        $readonly = str_starts_with($spec, '~');
        $spec = ltrim($spec, '~');
        $required = str_ends_with($spec, '!');
        $spec = rtrim($spec, '!');
        $type = $spec;
        $values = null;
        $ref = null;
        if (str_starts_with($spec, 'e:')) {
            $type = 'enum';
            $values = explode('|', substr($spec, 2));
        } elseif (str_starts_with($spec, 'ref:')) {
            $type = 'ref';
            $ref = substr($spec, 4);
        }

        return compact('type', 'required', 'readonly', 'values', 'ref');
    }
}
