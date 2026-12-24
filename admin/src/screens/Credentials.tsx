/**
 * WordPress dependencies
 */
import {
	Button,
	Modal,
	Notice,
	SelectControl,
	Spinner,
	TextControl,
} from '@wordpress/components';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal dependencies
 */
import { FocusableButton } from '../components/FocusableButton';
import type { Client } from '../api/client';
import {
	CREDENTIAL_TYPES,
	createCredential,
	listCredentialPage,
	revokeCredential,
	rotateCredential,
	secretMembers,
} from '../api/operations';
import type {
	Credential,
	CredentialPage,
	CredentialType,
} from '../api/operations';
import { credentialTypeLabel, timeLabel } from '../labels';
import { failureMessage } from '../messages';

const PER_PAGE = 20;

type Status = 'active' | 'revoked' | 'all';

export { credentialTypeLabel };

function memberLabel( member: string ): string {
	switch ( member ) {
		case 'token':
			return __( 'Token', 'webhook-craft' );
		case 'username':
			return __( 'Username', 'webhook-craft' );
		case 'password':
			return __( 'Password', 'webhook-craft' );
		default:
			return __( 'Key', 'webhook-craft' );
	}
}

function referencesLabel( credential: Credential ): string {
	if ( credential.references === null ) {
		return __( 'Unknown', 'webhook-craft' );
	}

	return sprintf(
		/* translators: %d: number of enabled flows. */
		_n(
			'%d enabled flow',
			'%d enabled flows',
			credential.references,
			'webhook-craft'
		),
		credential.references
	);
}

/**
 * Credentials (ARCHITECTURE.md §10, §14.4; ADR-0020). Secrets are write-only: typed once,
 * sent to the server, and never shown or returned again.
 *
 * @param props        Props.
 * @param props.client
 */
export function Credentials( { client }: { client: Client } ) {
	const [ status, setStatus ] = useState< Status >( 'active' );
	const [ pageNo, setPageNo ] = useState( 1 );
	const [ page, setPage ] = useState< CredentialPage | null >( null );
	const [ loading, setLoading ] = useState( true );
	const [ error, setError ] = useState< string | null >( null );
	const [ notice, setNotice ] = useState< string | null >( null );
	const [ reload, setReload ] = useState( 0 );
	const [ dialog, setDialog ] = useState<
		| { kind: 'create' }
		| { kind: 'rotate'; credential: Credential }
		| { kind: 'revoke'; credential: Credential }
		| null
	>( null );

	const refresh = useCallback(
		() => setReload( ( value ) => value + 1 ),
		[]
	);

	useEffect( () => {
		let current = true;
		setLoading( true );
		listCredentialPage( client, status, pageNo, PER_PAGE ).then(
			( result ) => {
				// A message from an action stays: the reload follows it.
				if ( current ) {
					setPage( result );
					setLoading( false );
				}
			},
			( failure ) => {
				if ( current ) {
					setError( failureMessage( failure ) );
					setLoading( false );
				}
			}
		);
		return () => {
			current = false;
		};
	}, [ client, status, pageNo, reload ] );

	const items = page?.items ?? [];
	const totalPages = page?.totalPages ?? 1;

	return (
		<div className="webhook-craft-credentials">
			<div className="webhook-craft-screen-header">
				<h1>{ __( 'Credentials', 'webhook-craft' ) }</h1>
				<Button
					variant="primary"
					onClick={ () => setDialog( { kind: 'create' } ) }
				>
					{ __( 'Add credential', 'webhook-craft' ) }
				</Button>
			</div>
			<p className="description">
				{ __(
					'Flows refer to a credential by name. Its secret is encrypted when saved and is never shown again; to change it, replace it.',
					'webhook-craft'
				) }
			</p>
			{ error !== null && (
				<Notice status="error" onRemove={ () => setError( null ) }>
					{ error }
				</Notice>
			) }
			{ notice !== null && (
				<Notice status="success" onRemove={ () => setNotice( null ) }>
					{ notice }
				</Notice>
			) }
			<SelectControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				label={ __( 'Show', 'webhook-craft' ) }
				value={ status }
				options={ [
					{ value: 'active', label: __( 'Active', 'webhook-craft' ) },
					{
						value: 'revoked',
						label: __( 'Revoked', 'webhook-craft' ),
					},
					{ value: 'all', label: __( 'All', 'webhook-craft' ) },
				] }
				onChange={ ( value: string ) => {
					setStatus(
						value === 'revoked' || value === 'all'
							? value
							: 'active'
					);
					setPageNo( 1 );
				} }
			/>
			{ loading && <Spinner /> }
			{ ! loading && items.length === 0 ? (
				<div className="webhook-craft-empty">
					<p>
						{ status === 'active'
							? __(
									'No credentials yet. Add one when a destination needs a token, a username and password, or an API key.',
									'webhook-craft'
								)
							: __( 'None to show.', 'webhook-craft' ) }
					</p>
				</div>
			) : (
				<table className="widefat striped webhook-craft-credentials-table">
					<thead>
						<tr>
							<th scope="col">
								{ __( 'Name', 'webhook-craft' ) }
							</th>
							<th scope="col">
								{ __( 'Type', 'webhook-craft' ) }
							</th>
							<th scope="col">
								{ __( 'Status', 'webhook-craft' ) }
							</th>
							<th scope="col">
								{ __( 'Used by', 'webhook-craft' ) }
							</th>
							<th scope="col">
								{ __( 'Secret last set', 'webhook-craft' ) }
							</th>
							<th scope="col">
								<span className="screen-reader-text">
									{ __( 'Actions', 'webhook-craft' ) }
								</span>
							</th>
						</tr>
					</thead>
					<tbody>
						{ items.map( ( item ) => (
							<tr key={ item.id }>
								<th scope="row">
									{ item.name }
									<span className="webhook-craft-subtle">
										{ sprintf(
											/* translators: %s: date and time. */
											__( 'Added %s', 'webhook-craft' ),
											timeLabel( item.createdAt )
										) }
									</span>
								</th>
								<td>
									{ credentialTypeLabel( item.type ) }
									{ item.header !== null && (
										<>
											{ ' · ' }
											<code>{ item.header }</code>
										</>
									) }
								</td>
								<td>
									{ item.active
										? __( 'Active', 'webhook-craft' )
										: sprintf(
												/* translators: %s: date and time. */
												__(
													'Revoked %s',
													'webhook-craft'
												),
												timeLabel( item.revokedAt )
											) }
								</td>
								<td>
									{ item.active
										? referencesLabel( item )
										: '—' }
								</td>
								<td>{ timeLabel( item.updatedAt ) }</td>
								<td>
									{ item.active && (
										<>
											<Button
												variant="link"
												onClick={ () =>
													setDialog( {
														kind: 'rotate',
														credential: item,
													} )
												}
												aria-label={ sprintf(
													/* translators: %s: credential name. The name must begin with the visible "Replace secret" (WCAG 2.5.3). */
													__(
														'Replace secret for %s',
														'webhook-craft'
													),
													item.name
												) }
											>
												{ __(
													'Replace secret',
													'webhook-craft'
												) }
											</Button>
											{ ' | ' }
											<Button
												variant="link"
												isDestructive
												onClick={ () =>
													setDialog( {
														kind: 'revoke',
														credential: item,
													} )
												}
												aria-label={ sprintf(
													/* translators: %s: credential name. */
													__(
														'Revoke %s',
														'webhook-craft'
													),
													item.name
												) }
											>
												{ __(
													'Revoke',
													'webhook-craft'
												) }
											</Button>
										</>
									) }
								</td>
							</tr>
						) ) }
					</tbody>
				</table>
			) }
			{ totalPages > 1 && (
				<div className="webhook-craft-pagination">
					<Button
						variant="secondary"
						disabled={ pageNo <= 1 }
						onClick={ () => setPageNo( pageNo - 1 ) }
					>
						{ __( 'Previous', 'webhook-craft' ) }
					</Button>
					<span>
						{ sprintf(
							/* translators: 1: current page, 2: number of pages. */
							__( 'Page %1$d of %2$d', 'webhook-craft' ),
							pageNo,
							totalPages
						) }
					</span>
					<Button
						variant="secondary"
						disabled={ pageNo >= totalPages }
						onClick={ () => setPageNo( pageNo + 1 ) }
					>
						{ __( 'Next', 'webhook-craft' ) }
					</Button>
				</div>
			) }
			{ dialog?.kind === 'create' && (
				<CredentialForm
					onClose={ () => setDialog( null ) }
					onSubmit={ async ( form ) => {
						const created = await createCredential(
							client,
							form.name,
							form.type,
							form.secret,
							form.header
						);
						setDialog( null );
						setError( null );
						setNotice(
							sprintf(
								/* translators: %s: credential name. */
								__(
									'Credential "%s" added. Choose it on a flow’s Destination tab.',
									'webhook-craft'
								),
								created.name
							)
						);
						refresh();
					} }
				/>
			) }
			{ dialog?.kind === 'rotate' && (
				<CredentialForm
					credential={ dialog.credential }
					onClose={ () => setDialog( null ) }
					onSubmit={ async ( form ) => {
						await rotateCredential(
							client,
							dialog.credential.id,
							form.secret
						);
						setDialog( null );
						setError( null );
						setNotice(
							__(
								'Secret replaced. Deliveries waiting to retry use the new one.',
								'webhook-craft'
							)
						);
						refresh();
					} }
				/>
			) }
			{ dialog?.kind === 'revoke' && (
				<RevokeDialog
					credential={ dialog.credential }
					onClose={ () => setDialog( null ) }
					onConfirm={ async () => {
						const credential = dialog.credential;
						setDialog( null );
						setError( null );
						setNotice( null );
						try {
							const { blocked } = await revokeCredential(
								client,
								credential.id
							);
							setNotice(
								blocked === null
									? __(
											'Credential revoked. Its waiting deliveries are blocked when their turn comes.',
											'webhook-craft'
										)
									: sprintf(
											/* translators: %d: number of deliveries. */
											_n(
												'Credential revoked. %d waiting delivery was blocked.',
												'Credential revoked. %d waiting deliveries were blocked.',
												blocked,
												'webhook-craft'
											),
											blocked
										)
							);
						} catch ( failure ) {
							setError( failureMessage( failure ) );
						}
						refresh();
					} }
				/>
			) }
		</div>
	);
}

interface FormValues {
	name: string;
	type: CredentialType;
	header: string;
	secret: Record< string, string >;
}

/**
 * Adds a credential, or replaces an existing one's secret. The secret fields live only in
 * this dialog: closing it drops what was typed.
 *
 * @param props            Props.
 * @param props.credential The credential whose secret is replaced; omitted to add one.
 * @param props.onClose    Closes the dialog.
 * @param props.onSubmit   Saves; a failure is shown in the dialog.
 */
function CredentialForm( {
	credential,
	onClose,
	onSubmit,
}: {
	credential?: Credential;
	onClose: () => void;
	onSubmit: ( values: FormValues ) => Promise< void >;
} ) {
	const known = CREDENTIAL_TYPES.find(
		( type ) => type === credential?.type
	);
	const [ name, setName ] = useState( '' );
	const [ type, setType ] = useState< CredentialType >( known ?? 'bearer' );
	const [ header, setHeader ] = useState( '' );
	const [ secret, setSecret ] = useState< Record< string, string > >( {} );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState< string | null >( null );

	const members = secretMembers( type );
	const complete =
		( credential !== undefined || name.trim() !== '' ) &&
		( type !== 'api_key_header' ||
			credential !== undefined ||
			header !== '' ) &&
		members.every( ( member ) => ( secret[ member ] ?? '' ) !== '' );

	const submit = async () => {
		setBusy( true );
		setError( null );
		try {
			await onSubmit( {
				name: name.trim(),
				type,
				header,
				secret: Object.fromEntries(
					members.map( ( member ) => [
						member,
						secret[ member ] ?? '',
					] )
				),
			} );
		} catch ( failure ) {
			setError( failureMessage( failure ) );
			setBusy( false );
		}
	};

	return (
		<Modal
			className="webhook-craft-modal"
			title={
				credential === undefined
					? __( 'Add credential', 'webhook-craft' )
					: sprintf(
							/* translators: %s: credential name. */
							__( 'Replace the secret of %s', 'webhook-craft' ),
							credential.name
						)
			}
			onRequestClose={ onClose }
		>
			<form
				className="webhook-craft-form"
				autoComplete="off"
				onSubmit={ ( event ) => {
					event.preventDefault();
					if ( complete && ! busy ) {
						void submit();
					}
				} }
			>
				{ error !== null && (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) }
				{ credential === undefined && (
					<>
						<TextControl
							__next40pxDefaultSize
							__nextHasNoMarginBottom
							label={ __( 'Name', 'webhook-craft' ) }
							help={ __(
								'Shown when choosing a credential for a flow. Not secret.',
								'webhook-craft'
							) }
							value={ name }
							maxLength={ 191 }
							onChange={ setName }
						/>
						<SelectControl
							__next40pxDefaultSize
							__nextHasNoMarginBottom
							label={ __( 'Type', 'webhook-craft' ) }
							value={ type }
							options={ CREDENTIAL_TYPES.map( ( entry ) => ( {
								value: entry,
								label: credentialTypeLabel( entry ),
							} ) ) }
							onChange={ ( value: string ) => {
								setType(
									CREDENTIAL_TYPES.find(
										( entry ) => entry === value
									) ?? 'bearer'
								);
								setSecret( {} );
							} }
						/>
						{ type === 'api_key_header' && (
							<TextControl
								__next40pxDefaultSize
								__nextHasNoMarginBottom
								label={ __( 'Header name', 'webhook-craft' ) }
								help={ __(
									'For example X-API-Key. Not secret.',
									'webhook-craft'
								) }
								value={ header }
								maxLength={ 64 }
								onChange={ setHeader }
							/>
						) }
					</>
				) }
				{ members.map( ( member ) => (
					<TextControl
						key={ member }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						type={ member === 'username' ? 'text' : 'password' }
						autoComplete={
							member === 'username' ? 'off' : 'new-password'
						}
						label={ memberLabel( member ) }
						value={ secret[ member ] ?? '' }
						onChange={ ( value: string ) =>
							setSecret( ( previous ) => ( {
								...previous,
								[ member ]: value,
							} ) )
						}
					/>
				) ) }
				<p className="description">
					{ __(
						'The secret is sent once over this connection, encrypted with the master key and never shown again.',
						'webhook-craft'
					) }
				</p>
				<div className="webhook-craft-modal-actions">
					<Button variant="secondary" onClick={ onClose }>
						{ __( 'Cancel', 'webhook-craft' ) }
					</Button>
					<FocusableButton
						variant="primary"
						type="submit"
						isBusy={ busy }
						disabled={ ! complete || busy }
					>
						{ credential === undefined
							? __( 'Add credential', 'webhook-craft' )
							: __( 'Replace secret', 'webhook-craft' ) }
					</FocusableButton>
				</div>
			</form>
		</Modal>
	);
}

function RevokeDialog( {
	credential,
	onClose,
	onConfirm,
}: {
	credential: Credential;
	onClose: () => void;
	onConfirm: () => void;
} ) {
	return (
		<Modal
			className="webhook-craft-modal"
			title={ sprintf(
				/* translators: %s: credential name. */
				__( 'Revoke %s?', 'webhook-craft' ),
				credential.name
			) }
			onRequestClose={ onClose }
		>
			<p>
				{ __(
					'Revoking is permanent. Deliveries waiting to use it are blocked, and flows that use it cannot send until they are given another credential.',
					'webhook-craft'
				) }
			</p>
			<p>
				{ sprintf(
					/* translators: 1: credential type, 2: date and time it was added. */
					__( '%1$s, added %2$s.', 'webhook-craft' ),
					credentialTypeLabel( credential.type ),
					timeLabel( credential.createdAt )
				) }
			</p>
			{ credential.references !== null && credential.references > 0 && (
				<Notice status="warning" isDismissible={ false }>
					{ sprintf(
						/* translators: %d: number of enabled flows. */
						_n(
							'%d enabled flow uses it.',
							'%d enabled flows use it.',
							credential.references,
							'webhook-craft'
						),
						credential.references
					) }
				</Notice>
			) }
			<div className="webhook-craft-modal-actions">
				<Button variant="secondary" onClick={ onClose }>
					{ __( 'Keep it', 'webhook-craft' ) }
				</Button>
				<Button variant="primary" isDestructive onClick={ onConfirm }>
					{ __( 'Revoke', 'webhook-craft' ) }
				</Button>
			</div>
		</Modal>
	);
}
