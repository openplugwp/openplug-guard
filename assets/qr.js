/**
 * Draws a QR code (byte mode, error correction L, versions 1 to 10) without sending the text anywhere.
 */
( function () {
	// Per version: total codewords, error correction codewords per block, blocks.
	const VERSIONS = [ [ 26, 7, 1 ], [ 44, 10, 1 ], [ 70, 15, 1 ], [ 100, 20, 1 ], [ 134, 26, 1 ], [ 172, 18, 2 ], [ 196, 20, 2 ], [ 242, 24, 2 ], [ 292, 30, 2 ], [ 346, 18, 4 ] ];
	const ALIGN = [ [], [ 6, 18 ], [ 6, 22 ], [ 6, 26 ], [ 6, 30 ], [ 6, 34 ], [ 6, 22, 38 ], [ 6, 24, 42 ], [ 6, 26, 46 ], [ 6, 28, 50 ] ];

	// Multiplication in the field used by QR codes.
	const multiply = ( x, y ) => {
		let z = 0;
		for ( let i = 7; i >= 0; i-- ) {
			z = ( z << 1 ) ^ ( ( z >>> 7 ) * 0x11d );
			z ^= ( ( y >>> i ) & 1 ) * x;
		}
		return z;
	};

	const correction = ( data, degree ) => {
		const divisor = new Array( degree ).fill( 0 );
		divisor[ degree - 1 ] = 1;
		let root = 1;
		for ( let i = 0; i < degree; i++ ) {
			for ( let j = 0; j < degree; j++ ) {
				divisor[ j ] = multiply( divisor[ j ], root ) ^ ( divisor[ j + 1 ] || 0 );
			}
			root = multiply( root, 2 );
		}
		const rest = new Array( degree ).fill( 0 );
		for ( const byte of data ) {
			const factor = byte ^ rest.shift();
			rest.push( 0 );
			divisor.forEach( ( value, i ) => ( rest[ i ] ^= multiply( value, factor ) ) );
		}
		return rest;
	};

	function encode( text ) {
		const bytes = [ ...new TextEncoder().encode( text ) ];
		const version = 1 + VERSIONS.findIndex( ( [ total, ecc, blocks ], i ) => bytes.length <= total - ecc * blocks - ( i < 9 ? 2 : 3 ) );
		if ( ! version ) {
			return null;
		}
		const [ total, ecc, blocks ] = VERSIONS[ version - 1 ];
		const capacity = total - ecc * blocks;

		// Data: mode, length, text, end, padding.
		let bits = '0100' + bytes.length.toString( 2 ).padStart( version < 10 ? 8 : 16, '0' ) + bytes.map( ( b ) => b.toString( 2 ).padStart( 8, '0' ) ).join( '' );
		bits += '0'.repeat( Math.min( 4, capacity * 8 - bits.length ) );
		bits += '0'.repeat( ( 8 - ( bits.length % 8 ) ) % 8 );
		const data = bits.match( /.{8}/g ).map( ( b ) => parseInt( b, 2 ) );
		for ( let pad = 0xec; data.length < capacity; pad ^= 0xec ^ 0x11 ) {
			data.push( pad );
		}

		// Blocks, each with its error correction, interleaved.
		const short = Math.floor( capacity / blocks );
		const longFrom = blocks - ( capacity % blocks );
		const parts = [];
		for ( let i = 0, at = 0; i < blocks; i++ ) {
			const length = short + ( i >= longFrom ? 1 : 0 );
			const part = data.slice( at, at + length );
			parts.push( { data: part, ecc: correction( part, ecc ) } );
			at += length;
		}
		const words = [];
		for ( let i = 0; i <= short; i++ ) {
			parts.forEach( ( part ) => i < part.data.length && words.push( part.data[ i ] ) );
		}
		for ( let i = 0; i < ecc; i++ ) {
			parts.forEach( ( part ) => words.push( part.ecc[ i ] ) );
		}

		// Fixed patterns. "fixed" marks the cells that hold no data.
		const size = version * 4 + 17;
		const cells = Array.from( { length: size }, () => new Array( size ).fill( 0 ) );
		const fixed = Array.from( { length: size }, () => new Array( size ).fill( false ) );
		const set = ( x, y, dark ) => {
			if ( x >= 0 && y >= 0 && x < size && y < size ) {
				cells[ y ][ x ] = dark ? 1 : 0;
				fixed[ y ][ x ] = true;
			}
		};
		for ( let i = 0; i < size; i++ ) {
			set( 6, i, i % 2 === 0 );
			set( i, 6, i % 2 === 0 );
		}
		for ( const [ cx, cy ] of [ [ 3, 3 ], [ size - 4, 3 ], [ 3, size - 4 ] ] ) {
			for ( let dy = -4; dy <= 4; dy++ ) {
				for ( let dx = -4; dx <= 4; dx++ ) {
					const ring = Math.max( Math.abs( dx ), Math.abs( dy ) );
					set( cx + dx, cy + dy, ring !== 2 && ring !== 4 );
				}
			}
		}
		const centers = ALIGN[ version - 1 ];
		const last = centers.length - 1;
		centers.forEach( ( cx, i ) => centers.forEach( ( cy, j ) => {
			if ( ( i === 0 && j === 0 ) || ( i === 0 && j === last ) || ( i === last && j === 0 ) ) {
				return;
			}
			for ( let dy = -2; dy <= 2; dy++ ) {
				for ( let dx = -2; dx <= 2; dx++ ) {
					set( cx + dx, cy + dy, Math.max( Math.abs( dx ), Math.abs( dy ) ) !== 1 );
				}
			}
		} ) );

		// Format: error correction L (01), mask 0.
		let rest = 0b01000;
		for ( let i = 0; i < 10; i++ ) {
			rest = ( rest << 1 ) ^ ( ( rest >>> 9 ) * 0x537 );
		}
		const format = ( ( 0b01000 << 10 ) | rest ) ^ 0x5412;
		const bit = ( value, i ) => ( value >>> i ) & 1;
		for ( let i = 0; i <= 5; i++ ) {
			set( 8, i, bit( format, i ) );
		}
		set( 8, 7, bit( format, 6 ) );
		set( 8, 8, bit( format, 7 ) );
		set( 7, 8, bit( format, 8 ) );
		for ( let i = 9; i < 15; i++ ) {
			set( 14 - i, 8, bit( format, i ) );
		}
		for ( let i = 0; i < 8; i++ ) {
			set( size - 1 - i, 8, bit( format, i ) );
		}
		for ( let i = 8; i < 15; i++ ) {
			set( 8, size - 15 + i, bit( format, i ) );
		}
		set( 8, size - 8, 1 );
		if ( version >= 7 ) {
			let left = version;
			for ( let i = 0; i < 12; i++ ) {
				left = ( left << 1 ) ^ ( ( left >>> 11 ) * 0x1f25 );
			}
			const info = ( version << 12 ) | left;
			for ( let i = 0; i < 18; i++ ) {
				set( size - 11 + ( i % 3 ), Math.floor( i / 3 ), bit( info, i ) );
				set( Math.floor( i / 3 ), size - 11 + ( i % 3 ), bit( info, i ) );
			}
		}

		// Data, in zigzag from the bottom right, with mask 0.
		let index = 0;
		for ( let right = size - 1; right >= 1; right -= 2 ) {
			if ( right === 6 ) {
				right = 5;
			}
			for ( let step = 0; step < size; step++ ) {
				for ( let side = 0; side < 2; side++ ) {
					const x = right - side;
					const y = ( ( right + 1 ) & 2 ) === 0 ? size - 1 - step : step;
					if ( ! fixed[ y ][ x ] ) {
						const dark = index < words.length * 8 ? bit( words[ index >>> 3 ], 7 - ( index & 7 ) ) : 0;
						cells[ y ][ x ] = dark ^ ( ( x + y ) % 2 === 0 ? 1 : 0 );
						index++;
					}
				}
			}
		}
		return cells;
	}

	function svg( text ) {
		const cells = encode( text );
		if ( ! cells ) {
			return '';
		}
		const path = cells.map( ( row, y ) => row.map( ( dark, x ) => ( dark ? `M${ x + 4 } ${ y + 4 }h1v1h-1z` : '' ) ).join( '' ) ).join( '' );
		const size = cells.length + 8;
		return `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ${ size } ${ size }" shape-rendering="crispEdges"><path fill="#fff" d="M0 0h${ size }v${ size }H0z"/><path fill="#000" d="${ path }"/></svg>`;
	}

	if ( typeof document === 'undefined' ) {
		module.exports = { svg };
		return;
	}
	document.querySelectorAll( '[data-openplug-qr]' ).forEach( ( element ) => {
		element.innerHTML = svg( element.dataset.openplugQr );
	} );
} )();
