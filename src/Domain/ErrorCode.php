<?php
/**
 * Stable error codes (§08). These are contract for the status screen, the
 * diagnostics buffer and the runbook; messages may change, codes may not.
 *
 * @package AivisOS
 */

declare( strict_types=1 );

namespace AivisOS\Domain;

final class ErrorCode {
	public const AUTH_401          = 'AIVIS_AUTH_401';
	public const ACCOUNT_403       = 'AIVIS_ACCOUNT_403';
	public const HTTP_TIMEOUT      = 'AIVIS_HTTP_TIMEOUT';
	public const HTTP_ERROR        = 'AIVIS_HTTP_ERROR';
	public const SCHEMA_INVALID    = 'AIVIS_SCHEMA_INVALID';
	public const SCOPE_MISMATCH    = 'AIVIS_SCOPE_MISMATCH';
	public const RETRACTED         = 'AIVIS_RETRACTED';
	public const NOT_GENERATED     = 'AIVIS_NOT_GENERATED';
	public const DB_WRITE          = 'AIVIS_DB_WRITE';
	public const PURGE_UNSUPPORTED = 'AIVIS_PURGE_UNSUPPORTED';
	public const PURGE_FAILED      = 'AIVIS_PURGE_FAILED';
	public const LOCKED            = 'AIVIS_LOCKED';
	/** §03: Aivis-OS answered 426 — this connector is below X-Aivis-Min-Client; nothing syncs until updated. */
	public const CLIENT_TOO_OLD    = 'AIVIS_CLIENT_TOO_OLD';
	/** §04: 429 from Aivis-OS; the tick yields and continues after Retry-After. */
	public const RATE_LIMITED      = 'AIVIS_RATE_LIMITED';
	/** §07a: a site language has no chain, or a chain is not assigned to any language. */
	public const LANGUAGE_UNASSIGNED = 'AIVIS_LANGUAGE_UNASSIGNED';
	/** §07a: Aivis-OS's languageCode for a chain's pages disagrees with the assignment. */
	public const LANGUAGE_MISMATCH   = 'AIVIS_LANGUAGE_MISMATCH';
	/** The site was switched to the other Aivis-OS instance; rows from the previous one stop serving. */
	public const ENVIRONMENT_SWITCHED = 'AIVIS_ENVIRONMENT_SWITCHED';
	/** §11: a page's address changed since Aivis-OS crawled it; reported, never acted on. */
	public const URL_MOVED           = 'AIVIS_URL_MOVED';
	/** §11b: an address Aivis-OS lists no longer leads to a published page here; reported, never acted on. */
	public const URL_GONE            = 'AIVIS_URL_GONE';
	/** An administrator chose "Disable here" for this page. Only "Restore" undoes it (§11). */
	public const ADMIN_DISABLED       = 'AIVIS_ADMIN_DISABLED';
	/** §06a — the admin chose another pipeline; the next sync walks everything. */
	public const PIPELINE_SWITCHED    = 'AIVIS_PIPELINE_SWITCHED';
	/** §06a — the selected instance does not offer the chosen pipeline (contract too old). */
	public const PIPELINE_UNAVAILABLE = 'AIVIS_PIPELINE_UNAVAILABLE';
}
