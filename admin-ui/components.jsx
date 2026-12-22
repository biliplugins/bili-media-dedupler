import { useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { motion } from 'framer-motion';
import { RiDashboardLine, RiFileCopyLine } from 'react-icons/ri';
import { TbAlertTriangle, TbLoader2 } from 'react-icons/tb';
import { Link } from 'wouter';
import { useHashLocation } from 'wouter/use-hash-location';
import { useIndexingStatus } from './utils';

export function Header() {
	return (
		<header className="flex items-center gap-3">
			<svg
				viewBox="0 0 4167 4167"
				xmlns="http://www.w3.org/2000/svg"
				xmlSpace="preserve"
				width="30"
				height="30"
				fill="currentColor"
				className="text-wp-blue"
			>
				<path
					d="M657.412 686.468H.063V275.625c0-139.684 106.817-246.506 246.506-246.506h410.843zm657.349-657.349H821.75v657.349h493.011zm657.349 0h-493.011v657.349h493.011zm657.349 0h-493.011v657.349h493.011zm821.686 246.506c0-139.684-106.817-246.506-246.506-246.506h-410.843v657.349h657.349zM.065 3233.694c0 131.47 106.817 246.506 246.506 246.506h410.843v-657.349H.065zM821.751 3480.2h493.011v-657.349H821.751zm1150.36-657.349H1479.1V3480.2h493.011zm328.674 657.349c0-16.434 8.219-41.082 16.434-57.521l246.506-599.817h-427.277v657.349zm1610.504-2423.986c-205.419-82.169-451.93 16.434-534.083 221.858l-49.301 115.036 755.951 312.241 49.301-115.036c90.388-205.419-8.219-451.93-221.858-534.083l-.011-.016ZM2473.326 3480.2c-8.214 16.434-8.214 32.867 0 57.521l123.255 435.491h-953.155c-49.301 0-82.169 32.867-82.169 82.169s32.867 82.169 82.169 82.169h986.023c24.653 0 49.301-16.434 65.735-32.867 16.434 0 24.653 0 41.087-8.214l460.144-254.725c16.434-8.219 32.867-24.653 32.867-41.087l57.521-139.684-747.747-328.674-65.73 147.903Zm123.255-312.241 747.747 328.674 673.756-1643.371-755.951-312.241zm-1364.025-895.624 903.881-517.665-903.881-517.665v1035.329Zm1396.839 386.195H.001V850.821h3451.08v98.602c-98.602 65.735-180.771 156.123-230.072 271.154zm-2300.72-246.506c0-49.301-32.867-82.169-82.169-82.169s-82.169 32.867-82.169 82.169 32.867 82.169 82.169 82.169 82.169-32.867 82.169-82.169m0-1314.697c0-49.301-32.867-82.169-82.169-82.169s-82.169 32.867-82.169 82.169 32.867 82.169 82.169 82.169 82.169-32.867 82.169-82.169m1972.046 657.349c0-57.521-32.867-115.036-82.169-139.684l-903.881-517.665c-49.301-32.867-115.036-32.867-164.337 0s-82.169 82.169-82.169 139.684v1035.35c0 57.521 32.867 115.036 82.169 139.684 24.653 16.434 57.521 24.648 82.169 24.648s57.521-8.214 82.169-24.648l903.881-517.665c49.301-24.653 82.169-82.169 82.169-139.684v-.021Z"
					fillRule="nonzero"
				/>
			</svg>
			<div className="flex flex-col">
				<h1 className="font-semibold">
					{ __(
						'Bili Plugins Media Dedupler',
						'bili-media-dedupler'
					) }
				</h1>
				<a
					href="https://biliplugins.com"
					target="_blank"
					rel="noopener noreferrer"
					className="text-sm text-slate-500 hover:text-wp-blue transition no-underline !shadow-none"
				>
					{ __( 'By Bili Plugins', 'bili-media-dedupler' ) }
				</a>
			</div>
			<div className="pb-5"></div>
		</header>
	);
}

const tabs = [
	{
		name: __( 'Dashboard', 'bili-media-dedupler' ),
		path: '/',
		icon: RiDashboardLine,
	},
	{
		name: __( 'Duplicates', 'bili-media-dedupler' ),
		path: '/duplicates',
		icon: RiFileCopyLine,
	},
];

export function Tabs() {
	const [ location ] = useHashLocation();

	return (
		<nav className="flex overflow-x-auto relative">
			{ tabs.map( ( tab ) => {
				const isActive = location === tab.path;
				const Icon = tab.icon;

				return (
					<Link
						key={ tab.path }
						href={ tab.path }
						aria-current={ isActive ? 'page' : undefined }
						className={ `relative flex shrink-0 items-center gap-2 px-3 py-2 hover:text-wp-blue cursor-pointer text-base font-medium transition whitespace-nowrap !shadow-none no-underline ${
							isActive ? 'text-wp-blue' : 'text-gray-500'
						}` }
					>
						<Icon className="size-5" />
						{ tab.name }
						{ isActive && (
							<motion.div
								layoutId="underline"
								className="absolute bottom-0 start-0 h-[3px] bg-wp-blue w-full"
								transition={ {
									type: 'spring',
									stiffness: 500,
									damping: 40,
								} }
							/>
						) }
					</Link>
				);
			} ) }
		</nav>
	);
}

// Gives each modal its own ids for its title and message.
let nextId = 0;

// Confirm button colours: red for destructive actions, blue for the rest.
const CONFIRM_CLASSES = {
	danger: 'bg-red-600 hover:bg-red-500 focus-visible:ring-red-600',
	primary: 'bg-wp-blue hover:bg-wp-blue-hover focus-visible:ring-wp-blue',
};

export const Modal = ( {
	isOpen,
	onClose,
	onConfirm,
	title,
	message,
	children,
	confirmLabel = __( 'Proceed', 'bili-media-dedupler' ),
	cancelLabel = __( 'Cancel', 'bili-media-dedupler' ),
	isLoading = false,
	showCancel = true,
	showIcon = true,
	variant = 'danger',
} ) => {
	const idRef = useRef( null );
	if ( idRef.current === null ) {
		idRef.current = `bilimd-modal-${ ++nextId }`;
	}
	const instanceId = idRef.current;
	const dialogRef = useRef( null );
	const firstButtonRef = useRef( null );

	// Focus the safe button on open, keep Tab inside the dialog, and return focus on close.
	useEffect( () => {
		if ( ! isOpen ) {
			return;
		}
		const previousFocus = dialogRef.current?.ownerDocument.activeElement;
		const field = dialogRef.current?.querySelector(
			'textarea, input, select'
		);
		( field || firstButtonRef.current )?.focus();

		const handleKeyDown = ( e ) => {
			if ( e.key === 'Escape' && ! isLoading ) {
				onClose();
				return;
			}
			if ( e.key !== 'Tab' || ! dialogRef.current ) {
				return;
			}
			const focusable = [
				...dialogRef.current.querySelectorAll(
					'button:not([disabled]), [href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
				),
			];
			if ( ! focusable.length ) {
				return;
			}
			const first = focusable[ 0 ];
			const last = focusable[ focusable.length - 1 ];
			const active = dialogRef.current.ownerDocument.activeElement;
			if (
				e.shiftKey &&
				( active === first || ! dialogRef.current.contains( active ) )
			) {
				e.preventDefault();
				last.focus();
			} else if (
				! e.shiftKey &&
				( active === last || ! dialogRef.current.contains( active ) )
			) {
				e.preventDefault();
				first.focus();
			}
		};
		document.addEventListener( 'keydown', handleKeyDown );
		return () => {
			document.removeEventListener( 'keydown', handleKeyDown );
			previousFocus?.focus?.();
		};
		// Only on open/close, so focus doesn't jump while the dialog re-renders.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ isOpen ] );

	if ( ! isOpen ) {
		return null;
	}

	const titleId = `${ instanceId }-title`;
	const messageId = `${ instanceId }-message`;

	return (
		<div style={ { position: 'fixed', inset: 0 } } className="z-[100000]">
			{ /* Backdrop */ }
			<div
				style={ { position: 'fixed', inset: 0 } }
				role="presentation"
				className="bg-gray-500/75"
				onClick={ isLoading ? undefined : onClose }
			/>

			{ /* Scroll container */ }
			<div
				style={ { position: 'fixed', inset: 0 } }
				className="z-10 w-screen overflow-y-auto"
			>
				<div className="flex min-h-full items-end justify-center p-4 text-center sm:items-center sm:p-0">
					<div
						ref={ dialogRef }
						role={ variant === 'danger' ? 'alertdialog' : 'dialog' }
						aria-modal="true"
						aria-labelledby={ title ? titleId : undefined }
						aria-describedby={ message ? messageId : undefined }
						className="relative transform overflow-hidden rounded-lg bg-white text-left shadow-xl sm:my-8 sm:w-full sm:max-w-lg"
					>
						<div className="bg-white px-4 pb-4 pt-5 sm:p-6 sm:pb-4">
							<div className="sm:flex sm:items-start">
								{ showIcon && (
									<div className="mx-auto flex size-12 shrink-0 items-center justify-center rounded-full bg-red-100 sm:mx-0 sm:size-10">
										<TbAlertTriangle
											aria-hidden="true"
											className="size-6 text-red-600"
										/>
									</div>
								) }
								<div
									className={ `mt-3 text-center sm:mt-0 sm:text-left ${
										showIcon ? 'sm:ml-4' : ''
									}` }
								>
									{ title && (
										<h3
											id={ titleId }
											className="text-base font-semibold text-gray-900"
										>
											{ title }
										</h3>
									) }
									{ message && (
										<div className="mt-2">
											<p
												id={ messageId }
												className="text-sm text-gray-500"
											>
												{ message }
											</p>
										</div>
									) }
									{ children && (
										<div className="mt-3">{ children }</div>
									) }
								</div>
							</div>
						</div>
						<div className="bg-gray-50 px-4 py-3 sm:flex sm:flex-row-reverse sm:px-6">
							<button
								type="button"
								ref={ showCancel ? undefined : firstButtonRef }
								onClick={ onConfirm }
								disabled={ isLoading }
								className={ `inline-flex w-full justify-center rounded-md px-3 py-2 text-sm font-semibold text-white shadow-sm focus:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-60 border-none cursor-pointer sm:ml-3 sm:w-auto ${
									CONFIRM_CLASSES[ variant ] ||
									CONFIRM_CLASSES.danger
								}` }
							>
								{ isLoading
									? __( 'Processing…', 'bili-media-dedupler' )
									: confirmLabel }
							</button>
							{ showCancel && (
								<button
									type="button"
									ref={ firstButtonRef }
									onClick={ onClose }
									disabled={ isLoading }
									className="mt-3 inline-flex w-full justify-center rounded-md bg-white px-3 py-2 text-sm font-semibold text-gray-900 shadow-sm ring-1 ring-inset ring-gray-300 hover:bg-gray-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-wp-blue disabled:opacity-50 border-none cursor-pointer sm:mt-0 sm:w-auto"
								>
									{ cancelLabel }
								</button>
							) }
						</div>
					</div>
				</div>
			</div>
		</div>
	);
};

export const SettingHeading = ( { title, description, htmlFor } ) => {
	const Title = htmlFor ? 'label' : 'span';
	return (
		<div>
			<Title
				htmlFor={ htmlFor }
				className="text-base font-normal text-slate-900"
			>
				{ title }
			</Title>
			{ description && (
				<p className="mt-1 text-sm text-slate-500">{ description }</p>
			) }
		</div>
	);
};

/**
 * Remove Duplicates button with its backup confirmation modal.
 *
 * @param {Object} props
 * @param {string} props.className Button classes.
 */
export const RemoveDuplicates = ( { className } ) => {
	const { data, startRemoveDuplicates, isRemovingDuplicates } =
		useIndexingStatus();
	const [ isModalOpen, setIsModalOpen ] = useState( false );
	const isIndexing = ( data?.media_in_queue || 0 ) > 0;

	return (
		<>
			<button
				type="button"
				onClick={ () => setIsModalOpen( true ) }
				disabled={
					isRemovingDuplicates ||
					isIndexing ||
					! data?.total_duplicates
				}
				className={ className }
			>
				{ isRemovingDuplicates
					? __( 'Removing…', 'bili-media-dedupler' )
					: __( 'Remove Duplicates', 'bili-media-dedupler' ) }
				{ isRemovingDuplicates && (
					<TbLoader2 className="h-4 w-4 animate-spin" aria-hidden />
				) }
			</button>
			<Modal
				isOpen={ isModalOpen }
				onClose={ () => setIsModalOpen( false ) }
				onConfirm={ () => {
					startRemoveDuplicates( undefined, {
						onSuccess: () => setIsModalOpen( false ),
					} );
				} }
				title={ __( 'Remove Duplicates', 'bili-media-dedupler' ) }
				message={ __(
					'Move all duplicate files to the plugin’s trash and point your posts to the original files? You can restore them from Trash later. We recommend taking a backup first.',
					'bili-media-dedupler'
				) }
				confirmLabel={ __(
					'Remove duplicates',
					'bili-media-dedupler'
				) }
				cancelLabel={ __( 'Cancel', 'bili-media-dedupler' ) }
				isLoading={ isRemovingDuplicates }
			/>
		</>
	);
};
