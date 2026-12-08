<?php

namespace CausedByArrayFuncs;

// The hardcoded array functions give each caused-by line the same change as the taintedness. So the lines of the keys
// do not go to the values, the lines of the values do not go to the keys, and the lines of an offset do not go to the
// other offsets.

$s = [];
$s['s'] = $_GET['a'];
$s['t'] = $_GET['b'];
$m = [];
$m[$_GET['k']] = 'x';
$m['s'] = $_GET['b'];
$k = [ $_GET['c'] ];
$v = [ $_GET['d'] ];

echo array_fill_keys( $k, $s )['a']['s']; // Caused by 10
foreach ( array_fill_keys( $k, $s ) as $key => $_ ) { echo $key; } // Caused by 19, 15
echo array_combine( $k, $v )[0]; // Caused by 16
foreach ( array_combine( $k, $v ) as $key => $_ ) { echo $key; } // Caused by 21, 15
echo array_combine( [ 'a' ], $m )['a']; // Caused by 14
echo array_flip( $m )['z']; // Caused by 13
foreach ( array_flip( $m ) as $key => $_ ) { echo $key; } // Caused by 24, 14
echo array_fill( 0, 2, $s )[0]['s']; // Caused by 10
echo array_pad( [], 3, $s )[0]['s']; // Caused by 10
echo array_reverse( $s, true )['s']; // Caused by 10
echo array_reverse( $s )['s']; // Caused by 10
foreach ( array_reverse( $m ) as $key => $_ ) { echo $key; } // Caused by 29, 13
echo array_replace( [ 'x' => 'y' ], $s )['s']; // Caused by 10
foreach ( array_replace( [ 'x' => 'y' ], $m ) as $key => $_ ) { echo $key; } // Caused by 31, 13
echo array_chunk( $s, 1, true )[0]['s']; // Caused by 10
echo array_chunk( $m, 1 )[0]['s']; // Caused by 14
echo array_merge_recursive( $m, [] )['s']; // Caused by 14
echo array_replace_recursive( $m, [] )['s']; // Caused by 14
echo array_diff_key( $m, [ 'x' => 1 ] )['s']; // Caused by 14
foreach ( array_diff_key( $m, [ 'x' => 1 ] ) as $key => $_ ) { echo $key; } // Caused by 37, 13
echo array_intersect( $m, $m )['s']; // Caused by 14
echo array_intersect_assoc( $m, $m )['s']; // Caused by 14
foreach ( array_intersect( $m, $m ) as $key => $_ ) { echo $key; } // Caused by 40, 13
echo array_unique( $m )['s']; // Caused by 14
echo array_filter( $m )['s']; // Caused by 14
foreach ( array_filter( $m ) as $key => $_ ) { echo $key; } // Caused by 43, 13
echo array_slice( $m, 1 )['s']; // Caused by 14
echo array_values( $m )[0]; // Caused by 14
echo implode( ',', $m ); // Caused by 14

/**
 * @param-taint $arg exec_sql_numkey
 */
function execNumkey( $arg ) {
}
execNumkey( array_flip( [ $_GET['x'] => 'safe' ] ) ); // SQLi (the keys of the argument are not lost)
foreach ( array_chunk( $m, 1, true ) as $key => $_ ) { echo $key; } // Safe (the outer keys are always integers)
foreach ( array_chunk( $m, 1, true )[0] as $key => $_ ) { echo $key; } // Caused by 55, 13
echo array_keys( array_chunk( $m, 1, true ) ); // Safe (the outer keys are always integers)

$d = [];
$d['s'] = $_GET['e'];
$d['t'] = $_GET['f'];
echo array_diff_key( $d, [ 's' => 1 ] ); // Caused by 60 (not 59: array_diff_key removes the offset 's')

function diffKeyLinks( $par ) {
	$arr = [ 's' => $par, 't' => 'safe' ];
	echo array_diff_key( $arr, [ 's' => 1 ] );
}
diffKeyLinks( $_GET['x'] ); // Safe, array_diff_key removes the offset 's'

function diffKeyLinksOther( $par ) {
	$arr = [ 's' => 'safe', 't' => $par ];
	echo array_diff_key( $arr, [ 's' => 1 ] );
}

diffKeyLinksOther( $_GET['x'] ); // TODO: XSS caused by 70 and 71.
