import domReady from '@wordpress/dom-ready';
import { createRoot, useEffect, useRef } from '@wordpress/element';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { FormProvider, useForm } from 'react-hook-form';
import { Toaster } from 'react-hot-toast';
import { Route, Router, Switch } from 'wouter';
import { useHashLocation } from 'wouter/use-hash-location';
import { Header, Tabs } from './components';
import Dashboard from './Dashboard';
import Duplicates, { EmptyTrash } from './Duplicates';
import { useSaveSettings } from './utils';
import './admin.css';

// Queries run only on mount or when asked: no refetch on tab focus or reconnect, no automatic retries.
const queryClient = new QueryClient( {
	defaultOptions: {
		queries: {
			refetchOnWindowFocus: false,
			refetchOnReconnect: false,
			retry: false,
		},
	},
} );

// One shared form for all settings (tabs read/write it via
// useFormContext). Saves the whole `bilimd_settings` option shortly after
// any field goes dirty, instead of each tab calling the REST API on its own.
const SettingsForm = ( { children } ) => {
	const methods = useForm( { defaultValues: window.bilimd.settings || {} } );
	const { mutateAsync: saveSettings } = useSaveSettings();
	const values = methods.watch();
	const saveTimeoutRef = useRef( null );
	const lastSentRef = useRef( null );

	useEffect( () => {
		if ( ! methods.formState.isDirty ) {
			return;
		}

		if ( saveTimeoutRef.current ) {
			clearTimeout( saveTimeoutRef.current );
		}
		saveTimeoutRef.current = setTimeout( async () => {
			// A slow save re-renders the form before it resets: don't send the same values twice.
			const sent = JSON.stringify( values );
			if ( sent === lastSentRef.current ) {
				return;
			}
			lastSentRef.current = sent;
			try {
				const response = await saveSettings( values );
				methods.reset( response.settings );
			} catch ( _ ) {
				// Let the same values be sent again after a failed save.
				lastSentRef.current = null;
			}
		}, 800 );

		return () => clearTimeout( saveTimeoutRef.current );
	}, [ values, methods, methods.formState.isDirty, saveSettings ] );

	return <FormProvider { ...methods }>{ children }</FormProvider>;
};

const App = () => (
	<QueryClientProvider client={ queryClient }>
		<Toaster toastOptions={ { className: 'text-sm text-gray-600 mt-8' } } />
		<SettingsForm>
			<Router hook={ useHashLocation }>
				<div className="bg-white border border-slate-200 shadow-sm rounded-2xl">
					<div className="px-6 pt-5 pb-5">
						<Header />
					</div>
					<div className="px-6">
						<Tabs />
					</div>
				</div>
				<div className="mt-6">
					<Switch>
						<Route path="/duplicates" component={ Duplicates } />
						<Route component={ Dashboard } />
					</Switch>
				</div>
			</Router>
		</SettingsForm>
	</QueryClientProvider>
);

domReady( () => {
	const rootElement = document.getElementById( 'bilimd-root' );
	if ( rootElement ) {
		const root = createRoot( rootElement );
		root.render( <App /> );
	}

	const emptyTrashRoot = document.getElementById( 'bilimd-empty-trash-root' );
	if ( emptyTrashRoot ) {
		const root = createRoot( emptyTrashRoot );
		root.render( <EmptyTrash /> );
	}
} );
