<?php

namespace App\Ubr\Infrastructure\Database;

/**
 * Nazwy tabel aplikacji (prefiks WordPressa + prefiks aplikacji `ubr_`).
 */
final class Tables
{
	public const ORGANIZATIONS = 'ubr_organizations';
	public const MEMBERS = 'ubr_organization_members';
	public const COMPANIES = 'ubr_companies';
	public const COMPANY_EXTERNAL_IDS = 'ubr_company_external_ids';
	public const COMPANY_EVIDENCE = 'ubr_company_evidence';
	public const PROSPECTS = 'ubr_organization_prospects';
	public const SEARCHES = 'ubr_discovery_searches';
	public const RESULTS = 'ubr_discovery_results';
	public const EVENTS = 'ubr_discovery_events';
	public const USAGE = 'ubr_usage_events';
	public const API_REQUESTS = 'ubr_api_requests';
	public const COMPANY_CHECKS = 'ubr_company_checks';
	public const VERIFICATION_QUEUE = 'ubr_verification_queue';
	public const ANALYSES = 'ubr_website_analyses';
	public const CONTACT_RUNS = 'ubr_contact_research_runs';
	public const CONTACTS = 'ubr_contacts';
	public const CONTACT_SOURCES = 'ubr_contact_sources';
	public const CONTACT_SCORE_HISTORY = 'ubr_contact_score_history';
	public const CONTACT_REVIEWS = 'ubr_contact_reviews';
	public const CONTACT_SUPPRESSIONS = 'ubr_contact_suppressions';
	public const PROSPECT_EVENTS = 'ubr_prospect_events';
	public const PROSPECT_NOTES = 'ubr_prospect_notes';
	public const PROSPECT_ACTIVITIES = 'ubr_prospect_activities';
	public const PROSPECT_FOLLOWUPS = 'ubr_prospect_followups';
	public const CLICKUP_CONNECTIONS = 'ubr_clickup_connections';
	public const CLICKUP_EXPORTS = 'ubr_clickup_exports';
	public const CLICKUP_JOBS = 'ubr_clickup_jobs';
	public const CLICKUP_RULES = 'ubr_clickup_rules';

	public const LEAD_INTELLIGENCE = 'ubr_lead_intelligence';

	public const LEAD_INSIGHTS = 'ubr_lead_insights';

	public const LEAD_HISTORY = 'ubr_lead_intelligence_history';

	public const ACTION_SNOOZES = 'ubr_action_snoozes';

	public const MANUAL_REVIEWS = 'ubr_manual_reviews';

	public const MANUAL_REVIEW_HISTORY = 'ubr_manual_review_history';

	public const COMPANY_PHONES = 'ubr_company_phones';

	public const PHONE_REVEALS = 'ubr_phone_reveals';

	public const CONTACT_PHONES = 'ubr_contact_phones';

	public const CONTACT_PHONE_LINKS = 'ubr_contact_phone_links';

	public const APOLLO_PEOPLE = 'ubr_apollo_people';

	public const APOLLO_MATCHES = 'ubr_apollo_matches';

	public const APOLLO_MATCH_HISTORY = 'ubr_apollo_match_history';

	public const PAGE_CACHE = 'ubr_page_cache';

	public const SEQ_CAMPAIGNS = 'ubr_seq_campaigns';

	public const SEQ_CAMPAIGN_STEPS = 'ubr_seq_campaign_steps';

	public const SEQ_SEQUENCES = 'ubr_seq_sequences';

	public const SEQ_MESSAGES = 'ubr_seq_messages';

	public const SEQ_MAILBOXES = 'ubr_seq_mailboxes';

	public const SEQ_SUPPRESSIONS = 'ubr_seq_suppressions';

	public const ONORBIT_CONNECTIONS = 'ubr_onorbit_connections';

	public const ONORBIT_EXPORTS = 'ubr_onorbit_exports';

	public const ONORBIT_JOBS = 'ubr_onorbit_jobs';

	public static function name(string $table): string
	{
		global $wpdb;

		return $wpdb->prefix . $table;
	}

	/**
	 * @return list<string>
	 */
	public static function all(): array
	{
		return [
			self::ORGANIZATIONS,
			self::MEMBERS,
			self::COMPANIES,
			self::COMPANY_EXTERNAL_IDS,
			self::COMPANY_EVIDENCE,
			self::PROSPECTS,
			self::SEARCHES,
			self::RESULTS,
			self::EVENTS,
			self::USAGE,
			self::API_REQUESTS,
			self::COMPANY_CHECKS,
			self::VERIFICATION_QUEUE,
			self::ANALYSES,
			self::CONTACT_RUNS,
			self::CONTACTS,
			self::CONTACT_SOURCES,
			self::CONTACT_SCORE_HISTORY,
			self::CONTACT_REVIEWS,
			self::CONTACT_SUPPRESSIONS,
			self::PROSPECT_EVENTS,
			self::PROSPECT_NOTES,
			self::PROSPECT_ACTIVITIES,
			self::PROSPECT_FOLLOWUPS,
			self::CLICKUP_CONNECTIONS,
			self::CLICKUP_EXPORTS,
			self::CLICKUP_JOBS,
			self::CLICKUP_RULES,
			self::LEAD_INTELLIGENCE,
			self::LEAD_INSIGHTS,
			self::LEAD_HISTORY,
			self::ACTION_SNOOZES,
			self::MANUAL_REVIEWS,
			self::MANUAL_REVIEW_HISTORY,
			self::COMPANY_PHONES,
			self::PHONE_REVEALS,
			self::CONTACT_PHONES,
			self::CONTACT_PHONE_LINKS,
			self::APOLLO_PEOPLE,
			self::APOLLO_MATCHES,
			self::APOLLO_MATCH_HISTORY,
			self::PAGE_CACHE,
			self::SEQ_CAMPAIGNS,
			self::SEQ_CAMPAIGN_STEPS,
			self::SEQ_SEQUENCES,
			self::SEQ_MESSAGES,
			self::SEQ_MAILBOXES,
			self::SEQ_SUPPRESSIONS,
			self::ONORBIT_CONNECTIONS,
			self::ONORBIT_EXPORTS,
			self::ONORBIT_JOBS,
		];
	}
}
