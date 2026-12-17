<?php
/**
 * Core transformer set.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Engine\Transform;

use WPVibes\WebhookCraft\Domain\Contracts\TransformerInterface;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\CollectionCount;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\CollectionFirst;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\CollectionJoin;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\CollectionLast;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\NumberRound;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\NumberToJsonNumber;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\TextDefault;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\TextLower;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\TextReplace;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\TextTrim;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\TextTruncate;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\TextUpper;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\TypeBoolean;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\TypeDecimal;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\TypeInteger;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\TypeString;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\ValueMap;

/**
 * The Phase 1 core transformers (docs/PHASE_1_PLAN.md, checkpoint 1B). `phone.normalize`
 * ships in Phase 4. Registering them with WordPress is a later phase; this list is the
 * source for that registration and for tests.
 */
final class CoreTransformers {

	/**
	 * New instances of every core transformer.
	 *
	 * @return list<TransformerInterface>
	 */
	public static function all(): array {
		return array(
			new TextTrim(),
			new TextUpper(),
			new TextLower(),
			new TextReplace(),
			new TextTruncate(),
			new TextDefault(),
			new ValueMap(),
			new TypeString(),
			new TypeInteger(),
			new TypeDecimal(),
			new TypeBoolean(),
			new NumberRound(),
			new NumberToJsonNumber(),
			new CollectionJoin(),
			new CollectionCount(),
			new CollectionFirst(),
			new CollectionLast(),
		);
	}
}
