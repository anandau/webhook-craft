import {
	JsonError,
	JsonObject,
	deleteIn,
	formatJsonText,
	parseJson,
	setIn,
	stringifyJson,
	valueAt,
} from '../src/json/strict';

function code( text: string ): string {
	try {
		parseJson( text );
	} catch ( error ) {
		return error instanceof JsonError
			? `${ error.code }@${ error.offset }`
			: 'other';
	}
	return 'accepted';
}

describe( 'exact JSON', () => {
	it( 'keeps member order, including keys that look like numbers', () => {
		const text = '{"b":1,"10":2,"2":3,"a":{"z":null,"1":[]}}';
		expect( stringifyJson( parseJson( text ) ) ).toBe( text );
	} );

	it( 'keeps {} and [] and null distinct', () => {
		const text = '{"o":{},"l":[],"n":null,"f":false,"z":0,"s":""}';
		const value = parseJson( text );
		expect( stringifyJson( value ) ).toBe( text );
		expect( valueAt( value, '/o' ) ).toBeInstanceOf( JsonObject );
		expect( valueAt( value, '/l' ) ).toEqual( [] );
		expect( valueAt( value, '/n' ) ).toBeNull();
		expect( valueAt( value, '/missing' ) ).toBeUndefined();
	} );

	it( 'accepts safe integers only', () => {
		expect( code( '9007199254740991' ) ).toBe( 'accepted' );
		expect( code( '-9007199254740991' ) ).toBe( 'accepted' );
		expect( code( '9007199254740992' ) ).toBe(
			'webhook_craft_json_integer_out_of_range@0'
		);
		expect( code( '[12.50]' ) ).toBe( 'webhook_craft_json_non_integer@1' );
		expect( code( '1e3' ) ).toBe( 'webhook_craft_json_non_integer@0' );
		expect( code( '-0' ) ).toBe( 'webhook_craft_json_negative_zero@0' );
		expect( code( '01' ) ).toBe( 'webhook_craft_json_trailing_data@1' );
	} );

	it( 'rejects duplicate and forbidden keys at any depth', () => {
		expect( code( '{"a":{"x":1,"x":2}}' ) ).toBe(
			'webhook_craft_json_duplicate_key@12'
		);
		expect( code( '{"__proto__":1}' ) ).toBe(
			'webhook_craft_json_forbidden_key@1'
		);
		expect( code( '[{"constructor":1}]' ) ).toBe(
			'webhook_craft_json_forbidden_key@2'
		);
		expect( () => new JsonObject().with( 'prototype', 1 ) ).toThrow(
			JsonError
		);
	} );

	it( 'decodes escapes and surrogate pairs, and rejects lone surrogates', () => {
		expect( parseJson( '"a\\n\\u00e9\\ud83d\\ude00\\/"' ) ).toBe(
			'a\né😀/'
		);
		expect( code( '"\\ud83d"' ) ).toBe(
			'webhook_craft_json_lone_surrogate@7'
		);
		expect( code( '"\\ude00"' ) ).toBe(
			'webhook_craft_json_lone_surrogate@1'
		);
		expect( code( '"a\nb"' ) ).toBe(
			'webhook_craft_json_control_character@2'
		);
		expect( code( '"\\x"' ) ).toBe( 'webhook_craft_json_invalid_escape@1' );
	} );

	it( 'reports malformed text with its offset', () => {
		expect( code( '' ) ).toBe( 'webhook_craft_json_unexpected_end@0' );
		expect( code( '{"a" 1}' ) ).toBe(
			'webhook_craft_json_unexpected_character@5'
		);
		expect( code( '[1,]' ) ).toBe(
			'webhook_craft_json_unexpected_character@3'
		);
		expect( code( '{"a":1} x' ) ).toBe(
			'webhook_craft_json_trailing_data@8'
		);
		expect( code( 'nul' ) ).toBe(
			'webhook_craft_json_unexpected_character@0'
		);
	} );

	it( 'pretty-prints with order kept', () => {
		expect( stringifyJson( parseJson( '{"b":[1,{}],"a":{}}' ), 2 ) ).toBe(
			'{\n  "b": [\n    1,\n    {}\n  ],\n  "a": {}\n}'
		);
	} );

	it( 'sets and deletes members in place, creating objects on the path', () => {
		const root = parseJson( '{"a":1,"b":{"c":2},"d":3}' ) as JsonObject;
		expect( stringifyJson( setIn( root, [ 'b', 'c' ], 5 ) ) ).toBe(
			'{"a":1,"b":{"c":5},"d":3}'
		);
		expect( stringifyJson( setIn( root, [ 'x', 'y' ], true ) ) ).toBe(
			'{"a":1,"b":{"c":2},"d":3,"x":{"y":true}}'
		);
		expect( stringifyJson( deleteIn( root, [ 'b', 'c' ] ) ) ).toBe(
			'{"a":1,"b":{},"d":3}'
		);
		expect( stringifyJson( root ) ).toBe( '{"a":1,"b":{"c":2},"d":3}' );
	} );

	it( 're-indents payload text without changing any token', () => {
		const payload =
			'{"total":"12.50","n":12.50,"e":1.0e2,"s":"a, b: {c}","l":[],"o":{}}';
		const formatted = formatJsonText( payload );
		expect( formatted ).toContain( '"n": 12.50' );
		expect( formatted ).toContain( '"e": 1.0e2' );
		expect( formatted ).toContain( '"s": "a, b: {c}"' );
		expect( formatted ).toContain( '"l": []' );
		expect( formatted.replace( /\s/g, '' ) ).toBe(
			payload.replace( /\s/g, '' ).replace( 'a,b:{c}', 'a,b:{c}' )
		);
		expect( formatJsonText( '{"a":' ) ).toBe( '{"a":' );
	} );
} );
