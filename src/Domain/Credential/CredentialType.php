<?php
/**
 * Credential types.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Domain\Credential;

/**
 * The credential types of ARCHITECTURE.md §10. Their rules are in `CredentialRules`.
 */
enum CredentialType: string {

	case BEARER         = 'bearer';
	case BASIC          = 'basic';
	case API_KEY_HEADER = 'api_key_header';
}
