/**
 * The checkout test site: its seed, and what it holds, read through WP-CLI.
 */
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import path from 'node:path';

/**
 * Runs one of this folder's PHP scripts on the checkout site and returns the JSON it prints
 * after the marker. WP-CLI gets 512 MB, which the latest WooCommerce needs (decision D10).
 *
 * @param script PHP script in this folder.
 * @param marker Prefix of the line holding the JSON.
 */
export function wpEval( script: string, marker: string ): string {
	const output = execFileSync(
		'npx',
		[
			'wp-env',
			'--config=.wp-env.e2e-woocommerce.json',
			'run',
			'cli',
			'wp',
			"--exec=ini_set('memory_limit', '512M');",
			'eval',
			// Required rather than run with eval-file, which cannot take its strict_types declaration.
			`require ABSPATH . 'wp-content/plugins/webhook-craft/tests/E2E/woocommerce/${ script }';`,
		],
		{ encoding: 'utf8' }
	);
	const line = output
		.split( '\n' )
		.find( ( candidate ) => candidate.startsWith( marker ) );
	if ( line === undefined ) {
		throw new Error( `${ script } printed no ${ marker } line.` );
	}
	return line.slice( marker.length );
}

export interface Seed {
	flow: number;
	products: { ker_sangri: number; lahsun: number };
	/** Path of the page with the classic shortcode checkout. */
	classic: string;
	/** Path of WooCommerce's checkout page, which holds the checkout block. */
	block: string;
}

export function seed(): Seed {
	return JSON.parse(
		readFileSync(
			path.join( process.env.WP_ARTIFACTS_PATH!, 'seed.json' ),
			'utf8'
		)
	) as Seed;
}

export interface Order {
	id: number;
	number: string;
	status: string;
	created_via: string;
}

export interface Delivery {
	id: number;
	flow_id: number;
	trigger_id: string;
	source_type: string | null;
	source_id: number | null;
	status: string;
	attempt_count: number;
	is_test: boolean;
	body: unknown;
}

export interface Report {
	/** WooCommerce version. */
	woocommerce: string;
	orders: Order[];
	deliveries: Delivery[];
}

export function inspect(): Report {
	return JSON.parse(
		wpEval( 'inspect.php', 'WEBHOOK_CRAFT_INSPECT=' )
	) as Report;
}

/**
 * The §16 A payload the pilot flow freezes for an order with this number.
 *
 * @param orderNumber Order number.
 */
export function expectedPayload(
	orderNumber: string
): Record< string, unknown > {
	const fixture = JSON.parse(
		readFileSync(
			path.join(
				process.cwd(),
				'tests',
				'Fixtures',
				'expected',
				'order-pilot.payload.json'
			),
			'utf8'
		)
	) as Record< string, unknown >;
	return { ...fixture, order_number: orderNumber };
}
