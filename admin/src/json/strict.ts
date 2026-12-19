/**
 * Exact JSON for flow definitions (ADR-0019 §2, ADR-0009, ADR-0011).
 *
 * Definitions cross the REST API as JSON text. This module parses that text into a tree that
 * keeps every value exactly:
 *
 * - object members stay in their written order, including keys that look like numbers,
 *   which plain JavaScript objects would move to the front;
 * - `{}` and `[]` stay distinct, and `null` stays distinct from a missing member;
 * - numbers are integers within ±(2^53 − 1); a fraction, an exponent or `-0` is rejected,
 *   as the server's configuration decoder rejects them;
 * - duplicate keys and the keys `__proto__`, `constructor` and `prototype` are rejected.
 *
 * Errors carry a stable code and the offset of the offending character.
 */

export type JsonValue =
	null | boolean | number | string | JsonValue[] | JsonObject;

/**
 * A JSON object with its members in written order. Immutable: updates return a new object.
 */
export class JsonObject {
	readonly entries: ReadonlyArray< readonly [ string, JsonValue ] >;

	constructor(
		entries: ReadonlyArray< readonly [ string, JsonValue ] > = []
	) {
		this.entries = entries;
	}

	has( key: string ): boolean {
		return this.entries.some( ( [ name ] ) => name === key );
	}

	get( key: string ): JsonValue | undefined {
		const entry = this.entries.find( ( [ name ] ) => name === key );
		return entry === undefined ? undefined : entry[ 1 ];
	}

	/**
	 * A copy with the member set: replaced in place when present, else appended.
	 *
	 * @param key   Member name.
	 * @param value Value.
	 */
	with( key: string, value: JsonValue ): JsonObject {
		if ( FORBIDDEN_KEYS.includes( key ) ) {
			throw new JsonError( 'webhook_craft_json_forbidden_key', 0 );
		}

		if ( ! this.has( key ) ) {
			return new JsonObject( [ ...this.entries, [ key, value ] ] );
		}

		return new JsonObject(
			this.entries.map( ( entry ) =>
				entry[ 0 ] === key ? ( [ key, value ] as const ) : entry
			)
		);
	}

	/**
	 * A copy without the member.
	 *
	 * @param key Member name.
	 */
	without( key: string ): JsonObject {
		return new JsonObject(
			this.entries.filter( ( [ name ] ) => name !== key )
		);
	}
}

export class JsonError extends Error {
	readonly code: string;

	readonly offset: number;

	constructor( code: string, offset: number ) {
		super( code );
		this.name = 'JsonError';
		this.code = code;
		this.offset = offset;
	}
}

const FORBIDDEN_KEYS: readonly string[] = [
	'__proto__',
	'constructor',
	'prototype',
];

/** Largest nesting depth accepted; the server's limit is lower and reports its own error. */
const MAX_DEPTH = 256;

const ESCAPES: Readonly< Record< string, string > > = {
	'"': '"',
	'\\': '\\',
	'/': '/',
	b: '\b',
	f: '\f',
	n: '\n',
	r: '\r',
	t: '\t',
};

class Parser {
	private position = 0;

	constructor( private readonly text: string ) {}

	parse(): JsonValue {
		this.whitespace();
		const value = this.value( 1 );
		this.whitespace();
		if ( this.position !== this.text.length ) {
			this.fail( 'webhook_craft_json_trailing_data' );
		}

		return value;
	}

	private fail( code: string ): never {
		throw new JsonError( code, this.position );
	}

	private whitespace(): void {
		while ( this.position < this.text.length ) {
			const char = this.text[ this.position ];
			if (
				char !== ' ' &&
				char !== '\t' &&
				char !== '\n' &&
				char !== '\r'
			) {
				return;
			}
			this.position++;
		}
	}

	private value( depth: number ): JsonValue {
		if ( depth > MAX_DEPTH ) {
			this.fail( 'webhook_craft_json_too_deep' );
		}

		const char = this.text[ this.position ];
		switch ( char ) {
			case '{':
				return this.object( depth );
			case '[':
				return this.array( depth );
			case '"':
				return this.string();
			case 't':
				return this.literal( 'true', true );
			case 'f':
				return this.literal( 'false', false );
			case 'n':
				return this.literal( 'null', null );
			default:
				if (
					char === '-' ||
					( char !== undefined && char >= '0' && char <= '9' )
				) {
					return this.number();
				}
				return this.fail(
					char === undefined
						? 'webhook_craft_json_unexpected_end'
						: 'webhook_craft_json_unexpected_character'
				);
		}
	}

	private literal< T extends JsonValue >( word: string, value: T ): T {
		if ( this.text.startsWith( word, this.position ) ) {
			this.position += word.length;
			return value;
		}

		return this.fail( 'webhook_craft_json_unexpected_character' );
	}

	private number(): number {
		const match = /-?(?:0|[1-9][0-9]*)(\.[0-9]+)?([eE][+-]?[0-9]+)?/y;
		match.lastIndex = this.position;
		const found = match.exec( this.text );
		if ( found === null ) {
			return this.fail( 'webhook_craft_json_invalid_number' );
		}

		const literal = found[ 0 ];
		if ( found[ 1 ] !== undefined || found[ 2 ] !== undefined ) {
			return this.fail( 'webhook_craft_json_non_integer' );
		}

		if ( literal === '-0' ) {
			return this.fail( 'webhook_craft_json_negative_zero' );
		}

		const value = Number( literal );
		if ( ! Number.isSafeInteger( value ) ) {
			return this.fail( 'webhook_craft_json_integer_out_of_range' );
		}

		this.position += literal.length;
		return value;
	}

	private string(): string {
		// Opening quote.
		this.position++;
		let out = '';
		for (;;) {
			const char = this.text[ this.position ];
			if ( char === undefined ) {
				return this.fail( 'webhook_craft_json_unterminated_string' );
			}

			if ( char === '"' ) {
				this.position++;
				return out;
			}

			if ( char.charCodeAt( 0 ) < 0x20 ) {
				return this.fail( 'webhook_craft_json_control_character' );
			}

			if ( char !== '\\' ) {
				out += char;
				this.position++;
				continue;
			}

			const escape = this.text[ this.position + 1 ];
			if ( escape === 'u' ) {
				out += this.unicode();
				continue;
			}

			const replacement =
				escape === undefined ? undefined : ESCAPES[ escape ];
			if ( replacement === undefined ) {
				return this.fail( 'webhook_craft_json_invalid_escape' );
			}

			out += replacement;
			this.position += 2;
		}
	}

	/**
	 * A `\uXXXX` escape, joining a surrogate pair. A lone surrogate is rejected, as the server
	 * rejects text that is not valid UTF-8.
	 */
	private unicode(): string {
		const high = this.hex( this.position + 2 );
		this.position += 6;
		if ( high >= 0xdc00 && high <= 0xdfff ) {
			this.position -= 6;
			return this.fail( 'webhook_craft_json_lone_surrogate' );
		}

		if ( high < 0xd800 || high > 0xdbff ) {
			return String.fromCharCode( high );
		}

		if (
			this.text[ this.position ] !== '\\' ||
			this.text[ this.position + 1 ] !== 'u'
		) {
			return this.fail( 'webhook_craft_json_lone_surrogate' );
		}

		const low = this.hex( this.position + 2 );
		if ( low < 0xdc00 || low > 0xdfff ) {
			return this.fail( 'webhook_craft_json_lone_surrogate' );
		}

		this.position += 6;
		return String.fromCharCode( high, low );
	}

	private hex( at: number ): number {
		const digits = this.text.slice( at, at + 4 );
		if ( ! /^[0-9a-fA-F]{4}$/.test( digits ) ) {
			return this.fail( 'webhook_craft_json_invalid_escape' );
		}

		return parseInt( digits, 16 );
	}

	private array( depth: number ): JsonValue[] {
		this.position++;
		const items: JsonValue[] = [];
		this.whitespace();
		if ( this.text[ this.position ] === ']' ) {
			this.position++;
			return items;
		}

		for (;;) {
			this.whitespace();
			items.push( this.value( depth + 1 ) );
			this.whitespace();
			const char = this.text[ this.position ];
			if ( char === ',' ) {
				this.position++;
				continue;
			}

			if ( char === ']' ) {
				this.position++;
				return items;
			}

			return this.fail(
				char === undefined
					? 'webhook_craft_json_unexpected_end'
					: 'webhook_craft_json_unexpected_character'
			);
		}
	}

	private object( depth: number ): JsonObject {
		this.position++;
		const entries: Array< [ string, JsonValue ] > = [];
		const seen = new Set< string >();
		this.whitespace();
		if ( this.text[ this.position ] === '}' ) {
			this.position++;
			return new JsonObject( entries );
		}

		for (;;) {
			this.whitespace();
			if ( this.text[ this.position ] !== '"' ) {
				return this.fail(
					this.text[ this.position ] === undefined
						? 'webhook_craft_json_unexpected_end'
						: 'webhook_craft_json_unexpected_character'
				);
			}

			const at = this.position;
			const key = this.string();
			if ( FORBIDDEN_KEYS.includes( key ) ) {
				throw new JsonError( 'webhook_craft_json_forbidden_key', at );
			}

			if ( seen.has( key ) ) {
				throw new JsonError( 'webhook_craft_json_duplicate_key', at );
			}

			seen.add( key );
			this.whitespace();
			if ( this.text[ this.position ] !== ':' ) {
				return this.fail( 'webhook_craft_json_unexpected_character' );
			}

			this.position++;
			this.whitespace();
			entries.push( [ key, this.value( depth + 1 ) ] );
			this.whitespace();
			const char = this.text[ this.position ];
			if ( char === ',' ) {
				this.position++;
				continue;
			}

			if ( char === '}' ) {
				this.position++;
				return new JsonObject( entries );
			}

			return this.fail(
				char === undefined
					? 'webhook_craft_json_unexpected_end'
					: 'webhook_craft_json_unexpected_character'
			);
		}
	}
}

/**
 * Parses JSON text exactly.
 *
 * @param  text JSON text.
 * @throws {JsonError} When the text is not accepted.
 */
export function parseJson( text: string ): JsonValue {
	return new Parser( text ).parse();
}

/**
 * Serializes a value. With an indent, the text is pretty-printed; members keep their order.
 *
 * @param  value  Value.
 * @param  indent Spaces per level; 0 for compact text.
 * @throws {JsonError} When a number is not a safe integer.
 */
export function stringifyJson( value: JsonValue, indent = 0 ): string {
	return write( value, indent, 0 );
}

function write( value: JsonValue, indent: number, level: number ): string {
	if (
		value === null ||
		typeof value === 'boolean' ||
		typeof value === 'string'
	) {
		return JSON.stringify( value );
	}

	if ( typeof value === 'number' ) {
		if ( ! Number.isSafeInteger( value ) || Object.is( value, -0 ) ) {
			throw new JsonError( 'webhook_craft_json_non_integer', 0 );
		}
		return String( value );
	}

	const items: string[] = Array.isArray( value )
		? value.map( ( item ) => write( item, indent, level + 1 ) )
		: value.entries.map(
				( [ key, item ] ) =>
					JSON.stringify( key ) +
					( indent > 0 ? ': ' : ':' ) +
					write( item, indent, level + 1 )
			);
	const [ open, close ] = Array.isArray( value )
		? [ '[', ']' ]
		: [ '{', '}' ];
	if ( items.length === 0 ) {
		return open + close;
	}

	if ( indent === 0 ) {
		return open + items.join( ',' ) + close;
	}

	const inner = '\n' + ' '.repeat( indent * ( level + 1 ) );
	return (
		open +
		inner +
		items.join( ',' + inner ) +
		'\n' +
		' '.repeat( indent * level ) +
		close
	);
}

/**
 * Re-indents JSON text without changing any token, so a payload's decimal literals (such
 * as `12.50`) stay exactly as the server wrote them. Text that is not well-formed is
 * returned unchanged.
 *
 * @param text   JSON text.
 * @param indent Spaces per level.
 */
export function formatJsonText( text: string, indent = 2 ): string {
	let out = '';
	let level = 0;
	let inString = false;
	let escaped = false;
	for ( let index = 0; index < text.length; index++ ) {
		const char = text[ index ] as string;
		if ( inString ) {
			out += char;
			if ( escaped ) {
				escaped = false;
			} else if ( char === '\\' ) {
				escaped = true;
			} else if ( char === '"' ) {
				inString = false;
			}
			continue;
		}

		switch ( char ) {
			case '"':
				inString = true;
				out += char;
				break;
			case '{':
			case '[': {
				const next = nextToken( text, index + 1 );
				if ( next === ( char === '{' ? '}' : ']' ) ) {
					out += char;
					break;
				}
				level++;
				out += char + '\n' + ' '.repeat( indent * level );
				break;
			}
			case '}':
			case ']': {
				const previous = out.trimEnd().slice( -1 );
				if ( previous === '{' || previous === '[' ) {
					out = out.trimEnd() + char;
					break;
				}
				level = Math.max( 0, level - 1 );
				out += '\n' + ' '.repeat( indent * level ) + char;
				break;
			}
			case ',':
				out += ',\n' + ' '.repeat( indent * level );
				break;
			case ':':
				out += ': ';
				break;
			case ' ':
			case '\t':
			case '\n':
			case '\r':
				break;
			default:
				out += char;
		}
	}

	return inString || level !== 0 ? text : out;
}

function nextToken( text: string, from: number ): string | undefined {
	for ( let index = from; index < text.length; index++ ) {
		const char = text[ index ];
		if ( char !== ' ' && char !== '\t' && char !== '\n' && char !== '\r' ) {
			return char;
		}
	}

	return undefined;
}

/**
 * The value at a JSON pointer, or undefined.
 *
 * @param root    Root value.
 * @param pointer RFC 6901 pointer.
 */
export function valueAt(
	root: JsonValue,
	pointer: string
): JsonValue | undefined {
	if ( pointer === '' ) {
		return root;
	}

	let current: JsonValue | undefined = root;
	for ( const token of pointer.slice( 1 ).split( '/' ) ) {
		const key = token.replace( /~1/g, '/' ).replace( /~0/g, '~' );
		if ( current instanceof JsonObject ) {
			current = current.get( key );
		} else if (
			Array.isArray( current ) &&
			/^(?:0|[1-9][0-9]*)$/.test( key )
		) {
			current = current[ Number( key ) ];
		} else {
			return undefined;
		}
	}

	return current;
}

/**
 * A copy of the root with the object member at a path set. Missing objects on the path are
 * created.
 *
 * @param root  Root object.
 * @param path  Member names from the root.
 * @param value Value.
 */
export function setIn(
	root: JsonObject,
	path: readonly string[],
	value: JsonValue
): JsonObject {
	const [ head, ...rest ] = path;
	if ( head === undefined ) {
		return root;
	}

	if ( rest.length === 0 ) {
		return root.with( head, value );
	}

	const child = root.get( head );
	return root.with(
		head,
		setIn(
			child instanceof JsonObject ? child : new JsonObject(),
			rest,
			value
		)
	);
}

/**
 * A copy of the root without the object member at a path.
 *
 * @param root Root object.
 * @param path Member names from the root.
 */
export function deleteIn(
	root: JsonObject,
	path: readonly string[]
): JsonObject {
	const [ head, ...rest ] = path;
	if ( head === undefined ) {
		return root;
	}

	if ( rest.length === 0 ) {
		return root.without( head );
	}

	const child = root.get( head );
	return child instanceof JsonObject
		? root.with( head, deleteIn( child, rest ) )
		: root;
}
