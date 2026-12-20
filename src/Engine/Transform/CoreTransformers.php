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
use WPVibes\WebhookCraft\Engine\Transform\Builtin\CollectionSum;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\CollectionUnique;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\CurrencyFormat;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\DateAdd;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\DateFormat;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\DateTimestamp;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\JsonStringify;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\NumberDivide;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\NumberFormat;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\NumberMinorUnits;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\NumberMultiply;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\NumberRound;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\NumberToJsonNumber;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\PhoneNormalize;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\TextDefault;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\TextLower;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\TextReplace;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\TextSplit;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\TextStripHtml;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\TextTitle;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\TextTrim;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\TextTruncate;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\TextUpper;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\TypeBoolean;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\TypeDecimal;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\TypeInteger;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\TypeString;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\UrlEncode;
use WPVibes\WebhookCraft\Engine\Transform\Builtin\ValueMap;

/**
 * The core transformers: the Phase 1 set (docs/PHASE_1_PLAN.md, checkpoint 1B) and the rest of
 * the ARCHITECTURE.md §8 catalog (docs/PHASE_4_PLAN.md, checkpoint 4A), including
 * `phone.normalize` on the bundled phone library (D54).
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
			new TextTitle(),
			new TextStripHtml(),
			new TextSplit(),
			new TextDefault(),
			new ValueMap(),
			new TypeString(),
			new TypeInteger(),
			new TypeDecimal(),
			new TypeBoolean(),
			new NumberRound(),
			new NumberMultiply(),
			new NumberDivide(),
			new NumberMinorUnits(),
			new NumberFormat(),
			new CurrencyFormat(),
			new NumberToJsonNumber(),
			new DateFormat(),
			new DateTimestamp(),
			new DateAdd(),
			new PhoneNormalize(),
			new CollectionJoin(),
			new CollectionCount(),
			new CollectionFirst(),
			new CollectionLast(),
			new CollectionSum(),
			new CollectionUnique(),
			new JsonStringify(),
			new UrlEncode(),
		);
	}
}
