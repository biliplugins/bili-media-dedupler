( function () {
	const { __ } = window.wp.i18n;

	// Adds the plugin's button beside "Add Media File" on the Media Library page.
	const addButton = () => {
		const mediaButton = document.querySelector(
			'.upload-php .page-title-action'
		);
		if ( ! mediaButton || document.querySelector( '.bilimd-btn' ) ) {
			return;
		}

		const svg = `<svg viewBox="0 0 4167 4167" xmlns="http://www.w3.org/2000/svg" xmlSpace="preserve" width="50" height="50" fill="white"><path d="M657.412 686.468H.063V275.625c0-139.684 106.817-246.506 246.506-246.506h410.843zm657.349-657.349H821.75v657.349h493.011zm657.349 0h-493.011v657.349h493.011zm657.349 0h-493.011v657.349h493.011zm821.686 246.506c0-139.684-106.817-246.506-246.506-246.506h-410.843v657.349h657.349zM.065 3233.694c0 131.47 106.817 246.506 246.506 246.506h410.843v-657.349H.065zM821.751 3480.2h493.011v-657.349H821.751zm1150.36-657.349H1479.1V3480.2h493.011zm328.674 657.349c0-16.434 8.219-41.082 16.434-57.521l246.506-599.817h-427.277v657.349zm1610.504-2423.986c-205.419-82.169-451.93 16.434-534.083 221.858l-49.301 115.036 755.951 312.241 49.301-115.036c90.388-205.419-8.219-451.93-221.858-534.083l-.011-.016ZM2473.326 3480.2c-8.214 16.434-8.214 32.867 0 57.521l123.255 435.491h-953.155c-49.301 0-82.169 32.867-82.169 82.169s32.867 82.169 82.169 82.169h986.023c24.653 0 49.301-16.434 65.735-32.867 16.434 0 24.653 0 41.087-8.214l460.144-254.725c16.434-8.219 32.867-24.653 32.867-41.087l57.521-139.684-747.747-328.674-65.73 147.903Zm123.255-312.241 747.747 328.674 673.756-1643.371-755.951-312.241zm-1364.025-895.624 903.881-517.665-903.881-517.665v1035.329Zm1396.839 386.195H.001V850.821h3451.08v98.602c-98.602 65.735-180.771 156.123-230.072 271.154zm-2300.72-246.506c0-49.301-32.867-82.169-82.169-82.169s-82.169 32.867-82.169 82.169 32.867 82.169 82.169 82.169 82.169-32.867 82.169-82.169m0-1314.697c0-49.301-32.867-82.169-82.169-82.169s-82.169 32.867-82.169 82.169 32.867 82.169 82.169 82.169 82.169-32.867 82.169-82.169m1972.046 657.349c0-57.521-32.867-115.036-82.169-139.684l-903.881-517.665c-49.301-32.867-115.036-32.867-164.337 0s-82.169 82.169-82.169 139.684v1035.35c0 57.521 32.867 115.036 82.169 139.684 24.653 16.434 57.521 24.648 82.169 24.648s57.521-8.214 82.169-24.648l903.881-517.665c49.301-24.653 82.169-82.169 82.169-139.684v-.021Z" fill-rule="nonzero"/></svg>`;
		const icon = `data:image/svg+xml,${ encodeURIComponent( svg ) }`;

		// Touch-size button on small screens, like the core one.
		const style = document.createElement( 'style' );
		style.id = 'bilimd-styles';
		style.textContent =
			'@media (max-width: 782px){ .bilimd-btn { min-height: 40px !important; line-height: 2.7 !important; } }';
		document.head.appendChild( style );

		const button = Object.assign( document.createElement( 'a' ), {
			href: 'upload.php?page=bili-media-dedupler',
			className: 'bilimd-btn',
			textContent: __( 'Media Dedupler', 'bili-media-dedupler' ),
		} );

		button.style.cssText = `display: inline-flex; align-items: center; padding: 0 10px 0 40px; text-decoration: none; background: url(${ icon }) no-repeat 10px center / 16px auto, #3858E9; color: #fff; border-radius: 3px; line-height: 2.1; box-sizing: border-box; margin-left: 8px; min-height: 30px; position: relative;top: -3px; transition: background-color 0.15s ease;`;
		button.addEventListener( 'mouseenter', () => {
			button.style.backgroundColor = '#2c46d4';
		} );
		button.addEventListener( 'mouseleave', () => {
			button.style.backgroundColor = '#3858E9';
		} );

		mediaButton.insertAdjacentElement( 'afterend', button );
	};

	document.addEventListener( 'DOMContentLoaded', addButton );
} )();
