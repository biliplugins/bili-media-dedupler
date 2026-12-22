import { __, _n, sprintf } from '@wordpress/i18n';
import { FaYoutube } from 'react-icons/fa';
import { HiChevronRight, HiOutlineUserGroup } from 'react-icons/hi';
import { MdOutlineSupportAgent } from 'react-icons/md';
import {
	TbArrowRight,
	TbCopy,
	TbDatabase,
	TbLoader2,
	TbReload,
	TbTrash,
} from 'react-icons/tb';
import { RemoveDuplicates } from './components';
import { useIndexingStatus } from './utils';

function FormatBytes( { bytes, decimals = 1, spacer = ' ' } ) {
	const isNum = Number.isFinite( bytes );
	const base = 1024;
	const units = [ 'B', 'KB', 'MB', 'GB', 'TB', 'PB', 'EB' ];

	let text = '0';
	if ( isNum ) {
		const b = Math.abs( bytes );
		if ( b < base ) {
			text = `${ b }${ spacer }${ units[ 0 ] }`;
		} else {
			const i = Math.min(
				Math.floor( Math.log( b ) / Math.log( base ) ),
				units.length - 1
			);
			const val = b / Math.pow( base, i );
			const str = val
				.toFixed( decimals )
				.replace( /\.0+$|(\.[0-9]*[1-9])0+$/g, '$1' );
			text = `${ str }${ spacer }${ units[ i ] }`;
		}
	}

	return text;
}

function Help() {
	const helpItems = [
		{
			icon: FaYoutube,
			title: __( 'YouTube Channel', 'bili-media-dedupler' ),
			description: __(
				'Explore tutorials, tips, and best practices',
				'bili-media-dedupler'
			),
			link: 'https://www.youtube.com/@MediaLibraryManager',
		},
		{
			icon: MdOutlineSupportAgent,
			title: __( 'Contact Support', 'bili-media-dedupler' ),
			description: __(
				'Get help from our team for any issues or questions',
				'bili-media-dedupler'
			),
			link: 'https://biliplugins.com/media-library-manager-support/',
		},
		{
			icon: HiOutlineUserGroup,
			title: __( 'Community', 'bili-media-dedupler' ),
			description: __(
				'Ask questions and learn from other WordPress users',
				'bili-media-dedupler'
			),
			link: 'https://www.facebook.com/groups/medialibrarymanager',
		},
	];

	return (
		<div>
			<h4 className="font-normal text-base text-gray-600 mb-4">
				{ __( 'NEED HELP?', 'bili-media-dedupler' ) }
			</h4>
			<div className="flex flex-col gap-4">
				{ helpItems.map(
					( { icon: Icon, title, description, link } ) => (
						<a
							key={ title }
							href={ link }
							target="_blank"
							rel="noreferrer"
							aria-label={ title }
							className="group flex items-center gap-6 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm no-underline transition hover:border-wp-blue/30 hover:shadow-md focus:outline-none focus:ring-2 focus:ring-wp-blue focus:ring-offset-2 cursor-pointer"
						>
							<Icon
								size={ 22 }
								className="shrink-0 text-slate-600 transition group-hover:text-wp-blue"
							/>
							<div className="min-w-0 flex-1">
								<h3 className="font-medium text-base text-slate-900">
									{ title }
								</h3>
								<p className="text-sm text-slate-500">
									{ description }
								</p>
							</div>
							<HiChevronRight
								size={ 22 }
								className="shrink-0 text-slate-400 transition group-hover:translate-x-0.5 group-hover:text-wp-blue"
								aria-hidden
							/>
						</a>
					)
				) }
			</div>
		</div>
	);
}

const Dashboard = () => {
	const { data, isFetching, refetch, startIndexing, isStarting } =
		useIndexingStatus();
	const isIndexing = ( data?.media_in_queue || 0 ) > 0;
	const isComplete = ( data?.indexed || 0 ) >= ( data?.total || 0 );

	return (
		<>
			<section className="space-y-6">
				<div className="grid grid-cols-1 md:grid-cols-3 gap-4">
					<div className="relative rounded-2xl border border-slate-200 bg-white shadow-sm p-6 space-y-4">
						<div className="flex justify-between items-center">
							<h3 className="text-base font-medium text-slate-900">
								{ __( 'Scan Status', 'bili-media-dedupler' ) }
							</h3>
							<button
								type="button"
								onClick={ refetch }
								disabled={ isFetching }
								className="absolute top-4 right-4 flex h-10 w-10 items-center justify-center rounded-lg bg-transparent text-wp-blue transition hover:text-wp-blue-hover focus:outline-none focus:ring-2 focus:ring-wp-blue disabled:opacity-50 border-none cursor-pointer"
								aria-label={ __(
									'Refresh',
									'bili-media-dedupler'
								) }
							>
								<TbReload
									className={ `h-5 w-5 ${
										isFetching ? 'animate-spin' : ''
									}` }
									aria-hidden
								/>
							</button>
						</div>
						<div className="flex flex-col gap-6 sm:flex-row sm:items-center sm:justify-between">
							<div className="flex items-baseline gap-2">
								<span className="text-3xl font-semibold tabular-nums text-wp-blue">
									{ data?.indexed?.toLocaleString() || 0 }
								</span>
								<span className="text-slate-400">/</span>
								<span className="text-xl text-slate-500">
									{ data?.total?.toLocaleString() || 0 }
								</span>
								<span className="text-sm text-slate-500">
									{ __( 'scanned', 'bili-media-dedupler' ) }
								</span>
							</div>
						</div>
						<div>
							<button
								type="button"
								onClick={ startIndexing }
								disabled={
									isIndexing || isComplete || isStarting
								}
								className="inline-flex items-center justify-center gap-2 rounded-xl px-5 py-2.5 text-sm font-medium text-wp-blue ring-1 ring-inset ring-wp-blue shadow-sm transition hover:bg-wp-blue/5 focus:outline-none focus:ring-2 focus:ring-wp-blue focus:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-60 bg-transparent border-none cursor-pointer"
							>
								{ isIndexing || isStarting
									? __( 'Scanning…', 'bili-media-dedupler' )
									: __(
											'Start Scanning',
											'bili-media-dedupler'
									  ) }
								{ ( isIndexing || isStarting ) && (
									<TbLoader2
										className="h-4 w-4 animate-spin"
										aria-hidden
									/>
								) }
							</button>
						</div>
					</div>

					{ /* Duplicate Size block */ }
					<div className="rounded-2xl border border-slate-200 bg-white shadow-sm p-6 space-y-4">
						<h3 className="text-base font-medium text-slate-900">
							{ __( 'Duplicate Status', 'bili-media-dedupler' ) }
						</h3>
						<div className="flex justify-between items-center">
							<p className="flex items-center gap-2 text-base text-slate-500">
								<TbCopy size={ 24 } className="text-wp-blue" />{ ' ' }
								{ __(
									'Total Duplicates',
									'bili-media-dedupler'
								) }
							</p>
							<p className="font-mono text-base text-gray-900">
								{ data?.total_duplicates?.toLocaleString() ||
									0 }
							</p>
						</div>
						<div className="flex justify-between items-center">
							<p className="flex items-center gap-2 text-base text-slate-500">
								<TbDatabase
									size={ 24 }
									className="text-wp-blue"
								/>{ ' ' }
								{ __(
									'Size of Duplicates',
									'bili-media-dedupler'
								) }
							</p>
							<p className="font-mono text-base text-gray-900">
								<FormatBytes
									bytes={ data?.total_duplicate_size || 0 }
								/>
							</p>
						</div>
						<div className="flex items-center justify-between gap-2 rounded-xl bg-slate-50 px-4 py-3">
							<p className="flex items-center gap-2 text-sm text-slate-700">
								<TbTrash
									size={ 20 }
									className="text-slate-500"
									aria-hidden
								/>
								{ sprintf(
									/* translators: %s: number of files in the plugin trash. */
									_n(
										'In trash: %s file',
										'In trash: %s files',
										data?.total_trashed || 0,
										'bili-media-dedupler'
									),
									(
										data?.total_trashed || 0
									).toLocaleString()
								) }
							</p>
							<a
								href={ window.bilimd.trashUrl }
								className="inline-flex items-center gap-1 text-sm font-medium text-wp-blue no-underline hover:text-wp-blue-hover focus:outline-none focus:ring-2 focus:ring-wp-blue"
							>
								{ __( 'View trash', 'bili-media-dedupler' ) }
								<TbArrowRight className="h-4 w-4" aria-hidden />
							</a>
						</div>
						<div className="flex flex-wrap gap-2">
							<button
								type="button"
								onClick={ () => {
									window.location.href =
										window.bilimd.duplicatesUrl;
								} }
								className="flex-1 inline-flex items-center justify-center gap-2 rounded-xl px-5 py-2.5 text-sm font-medium text-wp-blue ring-1 ring-inset ring-wp-blue shadow-sm transition hover:bg-wp-blue/5 focus:outline-none focus:ring-2 focus:ring-wp-blue focus:ring-offset-2 bg-transparent border-none cursor-pointer"
							>
								{ __(
									'Check Duplicates',
									'bili-media-dedupler'
								) }
							</button>
							<RemoveDuplicates className="flex-1 inline-flex items-center justify-center gap-2 rounded-xl bg-red-600 px-5 py-2.5 text-sm font-medium text-white shadow-sm transition hover:bg-red-700 focus:outline-none focus:ring-2 focus:ring-red-600 focus:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-60 border-none cursor-pointer" />
						</div>
					</div>
				</div>
			</section>
			<div className="border-t border-gray-200 my-4"></div>
			<Help />
		</>
	);
};

export default Dashboard;
