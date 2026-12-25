<?php
/**
 * Reads a model's reply.
 *
 * @package WPVibes\WebhookCraft
 */

declare(strict_types=1);

namespace WPVibes\WebhookCraft\Integrations\Ai;

use WPVibes\WebhookCraft\Domain\Data\DataValue;
use WPVibes\WebhookCraft\Domain\Data\ValueType;
use WPVibes\WebhookCraft\Engine\Json\JsonDecodeException;
use WPVibes\WebhookCraft\Engine\Json\StrictJsonDecoder;
use WPVibes\WebhookCraft\Integrations\Abilities\OutputPolicy;

/**
 * The reply format (ADR-0032 §3) and how it is read. The reply is untrusted input:
 *
 * - It must be one JSON object with exactly `candidate_json` (a string holding JSON),
 *   `assumptions` and `unresolved` (lists of strings). A reply wrapped in one Markdown code
 *   fence is read without the fence.
 * - Both texts are decoded with the strict configuration decoder and its size, depth and
 *   integer limits. `candidate_json` must decode to the expected container.
 * - At most MAX_NOTES notes of each kind are kept, each cut to MAX_NOTE_CHARS characters; a
 *   note holding a URL or an email address is replaced by `[withheld]`.
 *
 * A reply that does not fit raises MalformedReply with a fixed reason for the one corrective
 * retry; the reason never repeats reply text.
 */
final class ReplyReader {

	public const MAX_NOTES      = 10;
	public const MAX_NOTE_CHARS = 300;

	/**
	 * JSON Schema of the reply, passed to the provider.
	 *
	 * @return array<string, mixed>
	 */
	public static function schema(): array {
		$notes = array(
			'type'     => 'array',
			'maxItems' => self::MAX_NOTES,
			'items'    => array(
				'type'      => 'string',
				'maxLength' => self::MAX_NOTE_CHARS,
			),
		);

		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'candidate_json', 'assumptions', 'unresolved' ),
			'properties'           => array(
				'candidate_json' => array( 'type' => 'string' ),
				'assumptions'    => $notes,
				'unresolved'     => $notes,
			),
		);
	}

	/**
	 * Reads a reply.
	 *
	 * @param string    $text      Reply text.
	 * @param ValueType $container OBJECT for a definition, LIST for a transform chain.
	 * @return array{candidate: DataValue, assumptions: list<string>, unresolved: list<string>}
	 * @throws MalformedReply When the reply does not fit the format.
	 */
	public static function read( string $text, ValueType $container ): array {
		$decoder = StrictJsonDecoder::for_configuration();
		try {
			$reply = $decoder->decode( self::unfenced( $text ) );
		} catch ( JsonDecodeException $e ) {
			throw new MalformedReply( 'The reply was not one JSON object.' );
		}

		if ( ValueType::OBJECT !== $reply->type() ) {
			throw new MalformedReply( 'The reply was not one JSON object.' );
		}

		$keys = $reply->object_keys();
		sort( $keys );
		if ( array( 'assumptions', 'candidate_json', 'unresolved' ) !== $keys ) {
			throw new MalformedReply( 'The reply must have exactly the members candidate_json, assumptions and unresolved.' );
		}

		$json = $reply->object_get( 'candidate_json' )->raw();
		if ( ValueType::STRING !== $reply->object_get( 'candidate_json' )->type() || ! is_string( $json ) ) {
			throw new MalformedReply( 'candidate_json must be a string holding JSON.' );
		}

		try {
			$candidate = $decoder->decode( $json );
		} catch ( JsonDecodeException $e ) {
			throw new MalformedReply( 'candidate_json did not hold valid JSON within the size limits.' );
		}

		if ( $container !== $candidate->type() ) {
			throw new MalformedReply( ValueType::LIST === $container ? 'candidate_json must hold a JSON array of transform steps.' : 'candidate_json must hold one JSON object: the flow definition.' );
		}

		return array(
			'candidate'   => $candidate,
			'assumptions' => self::notes( $reply->object_get( 'assumptions' ) ),
			'unresolved'  => self::notes( $reply->object_get( 'unresolved' ) ),
		);
	}

	/**
	 * A reply without one surrounding Markdown code fence.
	 *
	 * @param string $text Reply text.
	 */
	private static function unfenced( string $text ): string {
		$text = trim( $text );
		if ( 1 === preg_match( '/^```[a-z]*\s*\n(.*)\n```$/Dsi', $text, $match ) ) {
			return $match[1];
		}

		return $text;
	}

	/**
	 * The notes of a list.
	 *
	 * @param DataValue $value Value.
	 * @return list<string>
	 * @throws MalformedReply When it is not a list of strings.
	 */
	private static function notes( DataValue $value ): array {
		if ( ValueType::LIST !== $value->type() ) {
			throw new MalformedReply( 'assumptions and unresolved must be lists of short strings.' );
		}

		$notes = array();
		foreach ( $value->list_items() as $item ) {
			$text = $item->raw();
			if ( ValueType::STRING !== $item->type() || ! is_string( $text ) ) {
				throw new MalformedReply( 'assumptions and unresolved must be lists of short strings.' );
			}

			// The decoder accepts only valid UTF-8, so the pattern always matches; counted
			// without mbstring, which is optional.
			$text = 1 === preg_match( '/^.{0,' . self::MAX_NOTE_CHARS . '}/su', $text, $cut ) ? trim( $cut[0] ) : '';
			if ( '' === $text ) {
				continue;
			}

			$notes[] = OutputPolicy::exposes( $text ) ? OutputPolicy::WITHHELD : $text;
			if ( count( $notes ) >= self::MAX_NOTES ) {
				break;
			}
		}

		return $notes;
	}
}
