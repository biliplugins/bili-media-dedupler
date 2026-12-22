import { __, _n, sprintf } from '@wordpress/i18n';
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

const Dashboard = () => {
	const { data, isFetching, refetch, startIndexing, isStarting } =
		useIndexingStatus();
	const isIndexing = ( data?.media_in_queue || 0 ) > 0;
	const isComplete = ( data?.indexed || 0 ) >= ( data?.total || 0 );

	return (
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
							disabled={ isIndexing || isComplete || isStarting }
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
							{ __( 'Total Duplicates', 'bili-media-dedupler' ) }
						</p>
						<p className="font-mono text-base text-gray-900">
							{ data?.total_duplicates?.toLocaleString() || 0 }
						</p>
					</div>
					<div className="flex justify-between items-center">
						<p className="flex items-center gap-2 text-base text-slate-500">
							<TbDatabase size={ 24 } className="text-wp-blue" />{ ' ' }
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
								( data?.total_trashed || 0 ).toLocaleString()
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
							{ __( 'Check Duplicates', 'bili-media-dedupler' ) }
						</button>
						<RemoveDuplicates className="flex-1 inline-flex items-center justify-center gap-2 rounded-xl bg-red-600 px-5 py-2.5 text-sm font-medium text-white shadow-sm transition hover:bg-red-700 focus:outline-none focus:ring-2 focus:ring-red-600 focus:ring-offset-2 disabled:cursor-not-allowed disabled:opacity-60 border-none cursor-pointer" />
					</div>
				</div>
			</div>
		</section>
	);
};

export default Dashboard;
