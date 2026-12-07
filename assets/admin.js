/**
 * Mapish for WooCommerce: settings screen motion.
 *
 * Draws the lines in the picture at the top of the screen, moves the highlight
 * from item to item while the sync is on, and counts up the number tiles.
 * It only changes how the page looks: it reads nothing and sends nothing.
 *
 * @package Mapish
 */
( function () {
	'use strict';

	var SVG_NS = 'http://www.w3.org/2000/svg';
	var CYCLE_MS = 1800;
	var motion = ! ( window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches );

	function toArray( list ) {
		return Array.prototype.slice.call( list );
	}

	function svgPath( d, className ) {
		var path = document.createElementNS( SVG_NS, 'path' );
		path.setAttribute( 'd', d );
		path.setAttribute( 'class', className );
		path.setAttribute( 'pathLength', '300' );
		return path;
	}

	function colourClass( node ) {
		var match = String( node.getAttribute( 'class' ) || '' ).match( /mapish-c-[a-z]+/ );
		return match ? match[ 0 ] : '';
	}

	function round( n ) {
		return Math.round( n * 10 ) / 10;
	}

	/**
	 * The node map: inputs on the left, Mapish in the middle, outputs on the right.
	 *
	 * @param {Element} hero The hero section.
	 */
	function initBoard( hero ) {
		var board = hero.querySelector( '.mapish-board' );
		var svg = board ? board.querySelector( '.mapish-wires' ) : null;
		var core = board ? board.querySelector( '.mapish-core' ) : null;
		if ( ! svg || ! core ) {
			return;
		}
		var inputs = toArray( board.querySelectorAll( '.mapish-lane-in .mapish-node' ) );
		var outputs = toArray( board.querySelectorAll( '.mapish-lane-out .mapish-node' ) );
		var inFlows = [];
		var outFlows = [];
		var current = -1;
		var timer = null;
		var queued = false;
		var live = hero.classList.contains( 'mapish-is-live' );

		function wire( sx, sy, ex, ey, side, colour ) {
			var bend = Math.max( 24, ( ex - sx ) * 0.5 );
			var d = 'M' + round( sx ) + ' ' + round( sy ) +
				' C' + round( sx + bend ) + ' ' + round( sy ) +
				' ' + round( ex - bend ) + ' ' + round( ey ) +
				' ' + round( ex ) + ' ' + round( ey );
			svg.appendChild( svgPath( d, 'mapish-wire mapish-wire-' + side + ' ' + colour ) );
			var flow = svgPath( d, 'mapish-flow mapish-flow-' + side + ' ' + colour );
			svg.appendChild( flow );
			return flow;
		}

		function draw() {
			queued = false;
			var box = board.getBoundingClientRect();
			var hub = core.getBoundingClientRect();
			if ( ! box.width || ! hub.width ) {
				return;
			}
			var cx = hub.left + ( hub.width / 2 ) - box.left;
			var cy = hub.top + ( hub.height / 2 ) - box.top;
			var r = hub.width / 2;
			svg.setAttribute( 'viewBox', '0 0 ' + round( box.width ) + ' ' + round( box.height ) );
			while ( svg.firstChild ) {
				svg.removeChild( svg.firstChild );
			}
			inFlows = inputs.map( function ( node ) {
				var n = node.getBoundingClientRect();
				return wire( n.right - box.left, n.top + ( n.height / 2 ) - box.top, cx - r, cy, 'in', colourClass( node ) );
			} );
			outFlows = outputs.map( function ( node ) {
				var n = node.getBoundingClientRect();
				return wire( cx + r, cy, n.left - box.left, n.top + ( n.height / 2 ) - box.top, 'out', colourClass( node ) );
			} );
			mark();
		}

		function queue() {
			if ( ! queued ) {
				queued = true;
				window.requestAnimationFrame( draw );
			}
		}

		function mark() {
			var all = inputs.concat( outputs, inFlows, outFlows );
			all.forEach( function ( item ) {
				item.classList.remove( 'is-active' );
			} );
			if ( current < 0 ) {
				return;
			}
			var i = current % inputs.length;
			var o = current % outputs.length;
			[ inputs[ i ], outputs[ o ], inFlows[ i ], outFlows[ o ] ].forEach( function ( item ) {
				if ( item ) {
					item.classList.add( 'is-active' );
				}
			} );
		}

		function next() {
			current = ( current + 1 ) % ( inputs.length * outputs.length );
			mark();
		}

		function start() {
			if ( timer || ! live || ! motion || document.hidden ) {
				return;
			}
			next();
			timer = window.setInterval( next, CYCLE_MS );
		}

		function stop() {
			if ( timer ) {
				window.clearInterval( timer );
				timer = null;
			}
		}

		draw();
		if ( window.ResizeObserver ) {
			new window.ResizeObserver( queue ).observe( board );
		} else {
			window.addEventListener( 'resize', queue );
		}
		window.addEventListener( 'load', queue );
		if ( document.fonts && document.fonts.ready ) {
			document.fonts.ready.then( queue );
		}

		if ( live && inputs.length && outputs.length ) {
			if ( motion ) {
				start();
				document.addEventListener( 'visibilitychange', function () {
					if ( document.hidden ) {
						stop();
					} else {
						start();
					}
				} );
			} else {
				current = 0;
				mark();
			}
		}
	}

	/**
	 * Count a number tile up from zero, then put back the site's own formatting.
	 *
	 * @param {Element} node The number.
	 */
	function countUp( node ) {
		var target = parseInt( node.getAttribute( 'data-mapish-count' ), 10 );
		var finalText = node.textContent;
		if ( ! motion || ! ( target > 1 ) ) {
			return;
		}
		var format = null;
		try {
			format = new window.Intl.NumberFormat( document.documentElement.lang || undefined );
		} catch ( e ) {
			format = null;
		}
		var duration = Math.min( 1200, 500 + ( target * 4 ) );
		var begin = null;
		function frame( time ) {
			if ( null === begin ) {
				begin = time;
			}
			var p = Math.min( 1, ( time - begin ) / duration );
			var value = Math.round( target * ( 1 - Math.pow( 1 - p, 3 ) ) );
			if ( p < 1 ) {
				node.textContent = format ? format.format( value ) : String( value );
				window.requestAnimationFrame( frame );
			} else {
				node.textContent = finalText;
			}
		}
		window.requestAnimationFrame( frame );
	}

	function init() {
		var wrap = document.querySelector( '.mapish-wrap' );
		if ( ! wrap ) {
			return;
		}
		var hero = wrap.querySelector( '.mapish-hero' );
		if ( hero ) {
			initBoard( hero );
		}
		toArray( wrap.querySelectorAll( '[data-mapish-count]' ) ).forEach( countUp );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
