/**
 * Defensive readers for REST answers: a response is untrusted input, and a malformed member
 * becomes a safe default rather than an exception.
 */

export type Data = Record< string, unknown >;

export function obj( value: unknown ): Data {
	return typeof value === 'object' &&
		value !== null &&
		! Array.isArray( value )
		? ( value as Data )
		: {};
}

export function list( value: unknown ): unknown[] {
	return Array.isArray( value ) ? value : [];
}

export function str( value: unknown, fallback = '' ): string {
	return typeof value === 'string' ? value : fallback;
}

export function nstr( value: unknown ): string | null {
	return typeof value === 'string' ? value : null;
}

export function int( value: unknown, fallback = 0 ): number {
	return typeof value === 'number' && Number.isSafeInteger( value )
		? value
		: fallback;
}

export function nint( value: unknown ): number | null {
	return typeof value === 'number' && Number.isSafeInteger( value )
		? value
		: null;
}

export function bool( value: unknown ): boolean {
	return value === true;
}
