import apiFetch from '@wordpress/api-fetch';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { useFormContext } from 'react-hook-form';
import { TbAlertTriangle, TbCopy } from 'react-icons/tb';
import { Modal, RemoveDuplicates, SettingHeading } from './components';

const Duplicates = () => {
	const { watch, setValue } = useFormContext();
	const excludeKeywords = watch( 'exclude_keywords' ) ?? [];

	const [ isOpen, setIsOpen ] = useState( false );
	const [ keywordsText, setKeywordsText ] = useState( '' );

	const openModal = () => {
		setKeywordsText( excludeKeywords.join( '\n' ) );
		setIsOpen( true );
	};

	const handleSave = () => {
		const keywords = keywordsText
			.split( '\n' )
			.map( ( keyword ) => keyword.trim() )
			.filter( Boolean );
		setValue( 'exclude_keywords', keywords, { shouldDirty: true } );
		setIsOpen( false );
	};

	return (
		<div className="relative space-y-4 font-sans text-slate-800 antialiased">
			<div className="rounded-2xl border border-slate-200 bg-white shadow-sm p-6 space-y-4">
				<h2 className="flex items-center gap-2 text-base font-medium text-slate-900">
					<TbCopy className="size-6 text-wp-blue" />
					{ __( 'Duplicates Settings', 'bili-media-dedupler' ) }
				</h2>

				<div className="flex items-start justify-between gap-2">
					<div className="flex-1">
						<span className="text-base text-slate-900">
							{ __( 'Exclude Media', 'bili-media-dedupler' ) }
						</span>
						<p className="mt-1 text-sm text-slate-500">
							{ __(
								'Exclude media matching these keywords from scanning, deduplication, restoration, and deletion.',
								'bili-media-dedupler'
							) }
						</p>
					</div>
					<button
						type="button"
						className="flex items-center justify-center gap-2 rounded-lg font-medium shadow-xs transition-all focus:outline-none focus-visible:ring-2 focus-visible:ring-wp-blue focus-visible:ring-offset-2 hover:cursor-pointer whitespace-nowrap text-slate-600 ring-1 ring-inset ring-slate-300 bg-white px-4 py-2 text-sm border-none cursor-pointer shrink-0"
						onClick={ openModal }
					>
						{ __( 'Edit Exclusions', 'bili-media-dedupler' ) }{ ' ' }
						{ !! excludeKeywords.length &&
							`(${ excludeKeywords.length })` }
					</button>
				</div>
			</div>

			<section className="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm space-y-4">
				<h3 className="flex items-center gap-2 text-base font-medium text-red-600">
					<TbAlertTriangle
						className="size-6 text-red-600"
						aria-hidden
					/>
					{ __( 'Danger Zone', 'bili-media-dedupler' ) }
				</h3>
				<div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
					<SettingHeading
						title={ __(
							'Remove Duplicates',
							'bili-media-dedupler'
						) }
						description={ __(
							'Moves all duplicate files to trash and points post content to the original files.',
							'bili-media-dedupler'
						) }
					/>
					<RemoveDuplicates className="flex shrink-0 self-start items-center justify-center gap-2 rounded-lg border-none bg-red-600 px-4 py-2 text-sm font-medium text-white shadow-xs whitespace-nowrap transition hover:bg-red-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-red-600 focus-visible:ring-offset-2 cursor-pointer disabled:cursor-not-allowed disabled:opacity-50 sm:self-auto" />
				</div>
			</section>

			<Modal
				isOpen={ isOpen }
				onClose={ () => setIsOpen( false ) }
				onConfirm={ handleSave }
				title={ __( 'Exclude Media', 'bili-media-dedupler' ) }
				message={ __(
					'One keyword per line. Any media whose file URL contains a keyword (case-insensitive) will be excluded.',
					'bili-media-dedupler'
				) }
				confirmLabel={ __( 'Save', 'bili-media-dedupler' ) }
				cancelLabel={ __( 'Cancel', 'bili-media-dedupler' ) }
				showIcon={ false }
				variant="primary"
			>
				<textarea
					aria-label={ __(
						'Keywords to exclude',
						'bili-media-dedupler'
					) }
					className="w-full rounded-md border border-gray-300 px-3 py-2 text-sm shadow-sm focus:border-wp-blue focus:outline-none"
					rows={ 8 }
					value={ keywordsText }
					onChange={ ( e ) => setKeywordsText( e.target.value ) }
					placeholder={ `${ __(
						'e.g.',
						'bili-media-dedupler'
					) } stock-photo\n2024/01/\n.svg` }
				/>
			</Modal>
		</div>
	);
};

/**
 * Empty Trash button of the Media → Duplicates page, with its confirmation.
 */
export const EmptyTrash = () => {
	const [ confirmOpen, setConfirmOpen ] = useState( false );
	const [ errorOpen, setErrorOpen ] = useState( false );
	const [ errorMessage, setErrorMessage ] = useState( '' );
	const [ isSubmitting, setIsSubmitting ] = useState( false );

	const handleEmptyTrash = async () => {
		setIsSubmitting( true );
		setConfirmOpen( false );
		try {
			await apiFetch( {
				path: '/bili-media-dedupler/v1/trash/empty',
				method: 'POST',
			} );
			window.location.reload();
		} catch ( err ) {
			setIsSubmitting( false );
			setErrorMessage(
				err?.message ||
					__(
						'Could not empty trash. Please try again.',
						'bili-media-dedupler'
					)
			);
			setErrorOpen( true );
		}
	};

	return (
		<div className="inline-block max-w-full font-sans text-slate-800 antialiased">
			<button
				type="button"
				className="button cursor-pointer disabled:cursor-not-allowed"
				onClick={ () => setConfirmOpen( true ) }
				disabled={ isSubmitting }
			>
				{ isSubmitting
					? __( 'Emptying…', 'bili-media-dedupler' )
					: __( 'Empty Trash', 'bili-media-dedupler' ) }
			</button>

			<Modal
				isOpen={ confirmOpen }
				onClose={ () => setConfirmOpen( false ) }
				onConfirm={ handleEmptyTrash }
				title={ __( 'Empty trash?', 'bili-media-dedupler' ) }
				message={ __(
					'This will permanently delete all media from the trash. This cannot be undone. Are you sure you want to continue?',
					'bili-media-dedupler'
				) }
				confirmLabel={ __( 'Empty trash', 'bili-media-dedupler' ) }
				cancelLabel={ __( 'Cancel', 'bili-media-dedupler' ) }
				isLoading={ isSubmitting }
			/>

			<Modal
				isOpen={ errorOpen }
				onClose={ () => setErrorOpen( false ) }
				onConfirm={ () => setErrorOpen( false ) }
				title={ __( 'Something went wrong', 'bili-media-dedupler' ) }
				message={ errorMessage }
				confirmLabel={ __( 'OK', 'bili-media-dedupler' ) }
				showCancel={ false }
				variant="primary"
			/>
		</div>
	);
};

export default Duplicates;
