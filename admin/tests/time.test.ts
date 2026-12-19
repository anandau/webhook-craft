import { parseBoot } from '../src/boot';
import { languageTag, setSiteTime, siteTimeZone, timeLabel } from '../src/time';

const AT = '2026-12-19T09:30:00Z';

afterEach( () => setSiteTime( { timeZone: '+00:00', locale: 'en-US' } ) );

describe( 'times in the site timezone', () => {
	it( 'uses the site timezone, not the browser’s, and names it', () => {
		setSiteTime( { timeZone: 'Asia/Kolkata', locale: 'en-US' } );
		expect( timeLabel( AT ) ).toMatch(
			/^Dec 19, 2026, 3:00\sPM GMT\+5:30$/
		);

		setSiteTime( { timeZone: 'America/New_York', locale: 'en-US' } );
		expect( timeLabel( AT ) ).toMatch( /^Dec 19, 2026, 4:30\sAM EST$/ );
	} );

	it( 'shifts by a fixed offset when the site has no named zone', () => {
		setSiteTime( { timeZone: '+05:30', locale: 'en-US' } );
		expect( timeLabel( AT ) ).toMatch(
			/^Dec 19, 2026, 3:00\sPM UTC\+05:30$/
		);
		setSiteTime( { timeZone: '-03:00', locale: 'en-US' } );
		expect( timeLabel( AT ) ).toMatch(
			/^Dec 19, 2026, 6:30\sAM UTC-03:00$/
		);
		setSiteTime( { timeZone: '+00:00', locale: 'en-US' } );
		expect( timeLabel( AT ) ).toMatch( /^Dec 19, 2026, 9:30\sAM UTC$/ );
	} );

	it( 'uses the WordPress language for the words', () => {
		setSiteTime( { timeZone: 'Europe/Berlin', locale: 'de-DE' } );
		expect( timeLabel( AT ) ).toContain( '19.12.2026' );
	} );

	it( 'shows a dash for no time and an unreadable time as it is', () => {
		expect( timeLabel( null ) ).toBe( '—' );
		expect( timeLabel( 'soon' ) ).toBe( 'soon' );
	} );

	it( 'reads the boot data defensively, falling back to UTC, never the browser zone', () => {
		expect( siteTimeZone( 'Asia/Kolkata' ) ).toBe( 'Asia/Kolkata' );
		expect( siteTimeZone( '+05:45' ) ).toBe( '+05:45' );
		expect( siteTimeZone( 'Not/AZone' ) ).toBe( '+00:00' );
		expect( siteTimeZone( '+25:00' ) ).toBe( '+00:00' );
		expect( siteTimeZone( 5.5 ) ).toBe( '+00:00' );
		expect( languageTag( 'pt_BR' ) ).toBe( 'pt-BR' );
		expect( languageTag( 'de_DE_formal' ) ).toBe( 'de-DE' );
		expect( languageTag( '<script>' ) ).toBe( 'en-US' );
		expect(
			parseBoot(
				{ timeZone: 'Asia/Kolkata', locale: 'hi_IN' },
				'https://example.com'
			).siteTime
		).toEqual( { timeZone: 'Asia/Kolkata', locale: 'hi-IN' } );
	} );
} );
