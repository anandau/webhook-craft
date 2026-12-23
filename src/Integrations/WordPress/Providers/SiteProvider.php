<?php
/**
 * Site data provider.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\WordPress\Providers;

use WPVibes\WebhookCraft\Domain\Contracts\DataProviderInterface;
use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\FieldDefinition;
use WPVibes\WebhookCraft\Domain\Data\ResolutionContext;
use WPVibes\WebhookCraft\Domain\Data\Sensitivity;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Domain\Event\EventEnvelope;
use WPVibes\WebhookCraft\Domain\Registry\ProviderDefinition;

/**
 * `site.*` (ARCHITECTURE.md §6.2): the site's name, home URL, timezone and locale, read when
 * the event is prepared.
 */
final class SiteProvider implements DataProviderInterface {

	/**
	 * Definition.
	 */
	public function definition(): ProviderDefinition {
		$standard = Sensitivity::STANDARD;

		return new ProviderDefinition(
			'site',
			__( 'Site', 'webhook-craft' ),
			array(
				new FieldDefinition( 'site.name', __( 'Site name', 'webhook-craft' ), ValueType::STRING, false, $standard ),
				new FieldDefinition( 'site.url', __( 'Site URL', 'webhook-craft' ), ValueType::STRING, false, $standard ),
				new FieldDefinition( 'site.timezone', __( 'Timezone', 'webhook-craft' ), ValueType::STRING, false, $standard ),
				new FieldDefinition( 'site.locale', __( 'Locale', 'webhook-craft' ), ValueType::STRING, false, $standard ),
			)
		);
	}

	/**
	 * Synthetic site values, for previews that must read nothing from the site (the agent
	 * tools, ADR-0029).
	 *
	 * @return array<string, DataValue>
	 */
	public static function sample(): array {
		return array(
			'site.name'     => DataValue::string( 'Example Site' ),
			'site.url'      => DataValue::string( 'https://example.com/' ),
			'site.timezone' => DataValue::string( 'UTC' ),
			'site.locale'   => DataValue::string( 'en_US' ),
		);
	}

	/**
	 * Every event is supported.
	 *
	 * @param EventEnvelope $event Event.
	 */
	public function supports( EventEnvelope $event ): bool {
		return true;
	}

	/**
	 * Resolves a field.
	 *
	 * @param string            $field_id Field ID.
	 * @param ResolutionContext $context  Context.
	 */
	public function resolve( string $field_id, ResolutionContext $context ): DataValue {
		return match ( $field_id ) {
			'site.name'     => DataValue::string( (string) get_bloginfo( 'name' ) ),
			'site.url'      => DataValue::string( home_url( '/' ) ),
			'site.timezone' => DataValue::string( wp_timezone_string() ),
			'site.locale'   => DataValue::string( get_locale() ),
			default         => DataValue::missing(),
		};
	}
}
