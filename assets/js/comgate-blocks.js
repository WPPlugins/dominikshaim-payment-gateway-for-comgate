/**
 * Block checkout registration for the Shaim Comgate gateway.
 */
( function ( windowObject ) {
	'use strict';

	if ( typeof windowObject.shaimRegisterPaymentMethod !== 'function' ) {
		return;
	}
	windowObject.shaimRegisterPaymentMethod( {
		name: 'shaim_comgate',
		settingsKey: 'shaim_comgate_data',
		fallbackTitle: 'Online platba kartou'
	} );
} )( window );
