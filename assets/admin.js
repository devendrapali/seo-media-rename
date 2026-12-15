/* global jQuery, SEOMR_BULK */
( function ( $ ) {
	'use strict';

	var cfg = window.SEOMR_BULK;
	var running = false;
	var stopRequested = false;
	var counts = {};

	var $start = $( '#seomr-start' );
	var $stop = $( '#seomr-stop' );
	var $progress = $( '#seomr-progress' );
	var $body = $( '#seomr-results tbody' );

	if ( ! $start.length ) {
		return;
	}

	$start.on( 'click', function () {
		if ( running ) {
			return;
		}
		var dry = $( '#seomr-dry' ).is( ':checked' );
		if ( ! dry && ! window.confirm( cfg.i18n.confirm ) ) {
			return;
		}
		running = true;
		stopRequested = false;
		counts = {};
		$body.empty();
		$start.prop( 'disabled', true );
		$stop.prop( 'disabled', false );
		step( 0, dry );
	} );

	$stop.on( 'click', function () {
		stopRequested = true;
	} );

	function step( offset, dry ) {
		$.post( cfg.ajaxUrl, {
			action: 'seomr_bulk',
			nonce: cfg.nonce,
			offset: offset,
			dry_run: dry ? 1 : 0
		} )
			.done( function ( res ) {
				if ( ! res || ! res.success ) {
					finish( ( res && res.data && res.data.message ) || cfg.i18n.error );
					return;
				}
				var data = res.data;
				data.rows.forEach( addRow );
				$progress.text(
					cfg.i18n.progress.replace( '%1$d', Math.min( data.next, data.total ) ).replace( '%2$d', data.total ) +
						' — ' + summary()
				);
				if ( data.done ) {
					finish( cfg.i18n.done );
				} else if ( stopRequested ) {
					finish( cfg.i18n.stopped );
				} else {
					step( data.next, dry );
				}
			} )
			.fail( function () {
				finish( cfg.i18n.error );
			} );
	}

	function addRow( row ) {
		counts[ row.status ] = ( counts[ row.status ] || 0 ) + 1;
		if ( $( '#seomr-hide-ok' ).is( ':checked' ) && ( row.status === 'unchanged' || row.status === 'skipped' ) ) {
			return;
		}
		var $id = $( '<td>' );
		if ( row.edit ) {
			$id.append( $( '<a>', { href: row.edit, target: '_blank', rel: 'noopener' } ).text( row.id ) );
		} else {
			$id.text( row.id );
		}
		var label = cfg.i18n.statuses[ row.status ] || row.status;
		$( '<tr>' )
			.addClass( 'seomr-status-' + row.status )
			.append( $id )
			.append( $( '<td>' ).append( $( '<code>' ).text( row.old ) ) )
			.append( $( '<td>' ).append( row.new ? $( '<code>' ).text( row.new ) : '' ) )
			.append( $( '<td>' ).text( label + ( row.message ? ' — ' + row.message : '' ) ) )
			.appendTo( $body );
	}

	function summary() {
		return Object.keys( counts )
			.map( function ( key ) {
				return ( cfg.i18n.statuses[ key ] || key ) + ': ' + counts[ key ];
			} )
			.join( ', ' );
	}

	function finish( message ) {
		running = false;
		$start.prop( 'disabled', false );
		$stop.prop( 'disabled', true );
		$progress.text( $progress.text() + ' ' + message );
	}
} )( jQuery );
