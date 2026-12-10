<?php

// Each variable of a list assignment gets only the links of its element.

function withParams( $p, $q ) {
	[ $x, $y ] = [ $p, $q ];
	echo $y;
}
withParams( $_GET['a'], 'safe' ); // Safe
withParams( 'safe', $_GET['a'] ); // Unsafe, caused by 6, 7

function withKeys( $p, $q ) {
	[ 'k1' => $x, 'k2' => $y ] = [ 'k1' => $p, 'k2' => $q ];
	echo $y;
}
withKeys( $_GET['a'], 'safe' ); // Safe
withKeys( 'safe', $_GET['a'] ); // Unsafe, caused by 13, 14

function withNested( $p, $q, $r ) {
	[ $x, [ $y, $z ] ] = [ $p, [ $q, $r ] ];
	echo $z;
}
withNested( $_GET['a'], $_GET['b'], 'safe' ); // Safe
withNested( 'safe', 'safe', $_GET['a'] ); // Unsafe, caused by 20, 21

function byRef( &$p, &$q ) {
	[ $p, $q ] = [ $q, $p ];
}
function testByRef() {
	$a = 'safe';
	$b = $_GET['b'];
	byRef( $a, $b );
	echo $b; // Safe
	echo $a; // Unsafe, caused by 31, 32, 27
}

function fromParam( $arr ) {
	[ $x, $y ] = $arr;
	echo $y;
}
fromParam( [ $_GET['a'], 'safe' ] ); // Safe
fromParam( [ 'safe', $_GET['a'] ] ); // Unsafe, caused by 38, 39

function fromParamWithKeys( $arr ) {
	[ 'k1' => $x, 'k2' => $y ] = $arr;
	echo $y;
}
fromParamWithKeys( [ 'k1' => $_GET['a'], 'k2' => 'safe' ] ); // Safe
fromParamWithKeys( [ 'k1' => 'safe', 'k2' => $_GET['a'] ] ); // Unsafe, caused by 45, 46
