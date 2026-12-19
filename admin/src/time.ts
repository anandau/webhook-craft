/**
 * Times in the site's timezone and the user's WordPress language, never the browser's
 * (product owner, PR #30 F4; ARCHITECTURE.md §2). The server sends both in the boot data:
 * the timezone as an IANA name (Asia/Kolkata) or, when the site is set to a fixed offset,
 * as that offset (+05:30). Every time shown names its zone.
 */

export interface SiteTime {
	/** IANA name or ±HH:MM offset, from wp_timezone_string(). */
	timeZone: string;
	/** BCP 47 language tag, from the WordPress locale. */
	locale: string;
}

const UTC: SiteTime = { timeZone: '+00:00', locale: 'en-US' };

let site: SiteTime = UTC;

const OFFSET = /^([+-])(\d{2}):(\d{2})$/;

/**
 * A WordPress locale (en_US, pt_BR, de_DE_formal) as a language tag Intl accepts, or en-US.
 *
 * @param value WordPress locale.
 */
export function languageTag( value: unknown ): string {
	if ( typeof value !== 'string' || value === '' ) {
		return 'en-US';
	}
	const parts = value.split( '_' ).slice( 0, 2 );
	try {
		return Intl.getCanonicalLocales( parts.join( '-' ) )[ 0 ] ?? 'en-US';
	} catch {
		return 'en-US';
	}
}

/**
 * The site's timezone if Intl knows it: a valid offset, or an IANA name the browser has.
 * Anything else is UTC, labelled as such; the browser's own zone is never used.
 *
 * @param value Timezone from the server.
 */
export function siteTimeZone( value: unknown ): string {
	if ( typeof value !== 'string' ) {
		return UTC.timeZone;
	}
	const offset = OFFSET.exec( value );
	if ( offset !== null ) {
		return Number( offset[ 3 ] ) < 60 && Number( offset[ 2 ] ) <= 14
			? value
			: UTC.timeZone;
	}
	try {
		new Intl.DateTimeFormat( 'en-US', { timeZone: value } );
		return value;
	} catch {
		return UTC.timeZone;
	}
}

/**
 * Sets the zone and language every later time label uses. Called once at start.
 *
 * @param settings Site time settings.
 */
export function setSiteTime( settings: SiteTime ): void {
	site = settings;
}

/**
 * A server time (RFC 3339, UTC) in the site's timezone with the zone named, or a dash.
 *
 * @param value Time.
 */
export function timeLabel( value: string | null ): string {
	if ( value === null ) {
		return '—';
	}

	const date = new Date( value );
	if ( Number.isNaN( date.getTime() ) ) {
		return value;
	}

	const offset = OFFSET.exec( site.timeZone );
	if ( offset === null ) {
		const text = new Intl.DateTimeFormat( site.locale, {
			dateStyle: 'medium',
			timeStyle: 'short',
			timeZone: site.timeZone,
		} ).format( date );
		return `${ text } ${ zoneName( date, site.timeZone ) ?? site.timeZone }`;
	}

	// A fixed offset: shift the instant and format it as UTC, then name the offset.
	const minutes =
		( offset[ 1 ] === '-' ? -1 : 1 ) *
		( Number( offset[ 2 ] ) * 60 + Number( offset[ 3 ] ) );
	const shifted = new Date( date.getTime() + minutes * 60000 );
	const text = new Intl.DateTimeFormat( site.locale, {
		dateStyle: 'medium',
		timeStyle: 'short',
		timeZone: 'UTC',
	} ).format( shifted );

	return minutes === 0 ? `${ text } UTC` : `${ text } UTC${ site.timeZone }`;
}

function zoneName( date: Date, timeZone: string ): string | undefined {
	return new Intl.DateTimeFormat( 'en-US', {
		timeZone,
		timeZoneName: 'short',
	} )
		.formatToParts( date )
		.find( ( part ) => part.type === 'timeZoneName' )?.value;
}
