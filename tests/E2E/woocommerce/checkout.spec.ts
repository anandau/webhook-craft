/**
 * Checkout (decision D56; 4C criteria 1 to 3). A guest places real cash-on-delivery orders on
 * the classic and the block checkout. Each order queues exactly one delivery of the pilot flow,
 * frozen with the ARCHITECTURE.md §16 A payload and held by the send gate, so nothing is sent.
 * An abandoned block checkout (a draft order on WooCommerce 9.0) queues nothing, and the same
 * checkout submitted twice queues one delivery.
 */
import { expect, test } from '@wordpress/e2e-test-utils-playwright';
import type { Page } from '@playwright/test';

import { expectedPayload, inspect, seed } from './site';
import type { Delivery, Order, Report } from './site';

// Customers check out as guests, without the administrator's login.
test.use( { storageState: { cookies: [], origins: [] } } );

/** Synthetic checkout details: the §16 A customer. */
const CUSTOMER = {
	first: 'ramesh',
	last: 'sharma',
	phone: '9876543210',
	email: 'customer@example.com',
	address: '12 Station Road',
	city: 'Jodhpur',
	postcode: '342001',
};

type Checkout = 'classic' | 'block';

/** How WooCommerce records the order's origin for each checkout. */
const CREATED_VIA: Record< Checkout, string > = {
	classic: 'checkout',
	block: 'store-api',
};

/**
 * Puts the §16 A items in the guest's cart: two Ker Sangri Pickle and one Lahsun Chutney.
 *
 * @param page Page.
 */
async function fillCart( page: Page ): Promise< void > {
	const { products } = seed();
	await page.goto( `/?add-to-cart=${ products.ker_sangri }&quantity=2` );
	await page.goto( `/?add-to-cart=${ products.lahsun }&quantity=1` );
}

/**
 * Opens the classic checkout and types the customer's details. Country and state are the
 * store's (India, Rajasthan), which WooCommerce fills in.
 *
 * @param page Page.
 */
async function fillClassic( page: Page ): Promise< void > {
	await page.goto( seed().classic );
	await expect( page.locator( 'form.checkout' ) ).toBeVisible();
	await page.locator( '#billing_first_name' ).fill( CUSTOMER.first );
	await page.locator( '#billing_last_name' ).fill( CUSTOMER.last );
	await page.locator( '#billing_address_1' ).fill( CUSTOMER.address );
	await page.locator( '#billing_city' ).fill( CUSTOMER.city );
	await page.locator( '#billing_postcode' ).fill( CUSTOMER.postcode );
	await page.locator( '#billing_phone' ).fill( CUSTOMER.phone );
	await page.locator( '#billing_email' ).fill( CUSTOMER.email );
	// The order review refreshes after edits; placing the order waits for it to settle.
	await page.locator( '#billing_email' ).blur();
	await expect( page.locator( '.blockUI' ) ).toHaveCount( 0 );
	await expect( page.locator( '#payment_method_cod' ) ).toBeChecked();
}

/**
 * Opens the block checkout and types the customer's details. The cart holds only virtual
 * products, so the checkout asks for a billing address and no shipping.
 *
 * @param page Page.
 */
async function fillBlock( page: Page ): Promise< void > {
	await page.goto( seed().block );
	await expect( page.locator( '#email' ) ).toBeVisible();
	await page.locator( '#email' ).fill( CUSTOMER.email );
	await page.locator( '#billing-first_name' ).fill( CUSTOMER.first );
	await page.locator( '#billing-last_name' ).fill( CUSTOMER.last );
	await page.locator( '#billing-address_1' ).fill( CUSTOMER.address );
	await page.locator( '#billing-city' ).fill( CUSTOMER.city );
	await page.locator( '#billing-postcode' ).fill( CUSTOMER.postcode );
	await page.locator( '#billing-phone' ).fill( CUSTOMER.phone );
	await page.locator( '#billing-phone' ).blur();
}

async function fill( page: Page, checkout: Checkout ): Promise< void > {
	await ( checkout === 'classic' ? fillClassic( page ) : fillBlock( page ) );
}

/**
 * Places the order and returns its ID, read from the order-received address.
 *
 * @param page     Page.
 * @param checkout Checkout.
 */
async function place( page: Page, checkout: Checkout ): Promise< number > {
	await page
		.locator(
			checkout === 'classic'
				? '#place_order'
				: '.wc-block-components-checkout-place-order-button'
		)
		.click();
	await page.waitForURL( /order-received[/=]\d+/, { timeout: 60_000 } );
	const match = /order-received[/=](\d+)/.exec( page.url() );
	expect( match ).not.toBeNull();
	return Number( match?.[ 1 ] );
}

function newOrders( before: Report, after: Report ): Order[] {
	const known = new Set( before.orders.map( ( order ) => order.id ) );
	return after.orders.filter( ( order ) => ! known.has( order.id ) );
}

function deliveriesOf( report: Report, orderId: number ): Delivery[] {
	return report.deliveries.filter(
		( delivery ) =>
			delivery.source_type === 'order' && delivery.source_id === orderId
	);
}

/**
 * Checks that the checkout made exactly one order, and that the order queued exactly one
 * delivery: the pilot flow's, with the §16 A body, held by the send gate with no attempt.
 *
 * @param before   What the site held before the checkout.
 * @param orderId  The placed order's ID.
 * @param checkout Checkout.
 */
async function expectOneDelivery(
	before: Report,
	orderId: number,
	checkout: Checkout
): Promise< void > {
	await expect
		.poll( () => deliveriesOf( inspect(), orderId ).length, {
			timeout: 30_000,
		} )
		.toBeGreaterThan( 0 );
	const after = inspect();

	const placed = newOrders( before, after );
	expect(
		placed.map( ( order ) => [ order.id, order.status, order.created_via ] )
	).toEqual( [ [ orderId, 'processing', CREATED_VIA[ checkout ] ] ] );

	const deliveries = deliveriesOf( after, orderId );
	expect(
		deliveries.map( ( delivery ) => ( {
			flow: delivery.flow_id,
			trigger: delivery.trigger_id,
			status: delivery.status,
			attempts: delivery.attempt_count,
			test: delivery.is_test,
		} ) )
	).toEqual( [
		{
			flow: seed().flow,
			trigger: 'wc.order.submitted',
			status: 'queued',
			attempts: 0,
			test: false,
		},
	] );
	expect( deliveries[ 0 ]?.body ).toEqual(
		expectedPayload( placed[ 0 ]?.number ?? '' )
	);
	// Nothing else was queued for any other record.
	expect( after.deliveries ).toHaveLength( before.deliveries.length + 1 );
}

for ( const checkout of [ 'classic', 'block' ] as const ) {
	test( `a ${ checkout } cash-on-delivery checkout queues one delivery with the pilot payload`, async ( {
		page,
	} ) => {
		const before = inspect();
		await fillCart( page );
		await fill( page, checkout );
		const orderId = await place( page, checkout );
		await expect(
			page.getByText( 'Cash on delivery' ).first()
		).toBeVisible();

		// Seeing the order confirmation again fires nothing more.
		await page.reload();
		await expectOneDelivery( before, orderId, checkout );
	} );

	test( `the same ${ checkout } checkout submitted twice queues one delivery`, async ( {
		page,
	} ) => {
		const before = inspect();
		await fillCart( page );
		await fill( page, checkout );

		// The browser's checkout request reaches the site twice, one after the other, as a
		// repeated submission would; the customer sees the first answer.
		const seen: { second?: { status: number; text: string } } = {};
		await page.route(
			( url ) =>
				checkout === 'classic'
					? url.searchParams.get( 'wc-ajax' ) === 'checkout'
					: url.toString().includes( 'wc/store/v1/checkout' ),
			async ( route ) => {
				if ( route.request().method() !== 'POST' ) {
					await route.continue();
					return;
				}
				const first = await route.fetch();
				const again = await route.fetch();
				seen.second = {
					status: again.status(),
					text: await again.text(),
				};
				await route.fulfill( { response: first } );
			}
		);
		const orderId = await place( page, checkout );

		const repeated = seen.second;
		if ( repeated === undefined ) {
			throw new Error( 'The checkout request was not repeated.' );
		}
		if ( checkout === 'classic' ) {
			// The classic checkout answers 200 with a failure result: the cart is now empty.
			expect( repeated.status ).toBe( 200 );
			expect(
				( JSON.parse( repeated.text ) as { result: string } ).result
			).toBe( 'failure' );
		} else {
			expect( repeated.status ).toBeGreaterThanOrEqual( 400 );
		}
		await expectOneDelivery( before, orderId, checkout );
	} );
}

test( 'an abandoned block checkout queues nothing', async ( { page } ) => {
	const before = inspect();
	await fillCart( page );
	await fillBlock( page );
	// The customer leaves without placing the order.
	await page.goto( '/' );

	// WooCommerce 9.0 keeps a draft order for the session from the moment the checkout opens;
	// later versions create the order only when it is placed. Either way nothing is submitted.
	const expected = before.woocommerce.startsWith( '9.0.' )
		? [ 'checkout-draft' ]
		: [];
	await expect
		.poll(
			() =>
				newOrders( before, inspect() ).map( ( order ) => order.status ),
			{ timeout: 10_000 }
		)
		.toEqual( expected );
	expect( inspect().deliveries ).toHaveLength( before.deliveries.length );
} );
