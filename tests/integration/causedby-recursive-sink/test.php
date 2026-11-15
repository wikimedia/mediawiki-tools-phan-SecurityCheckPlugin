<?php

// At a recursive call, the sink lines of the callee already have the line of the call. The value of the parameter
// enters the callee at the line of the call itself, because the argument has no line. The line of the call must not
// become its own preceding line. With --analyze-twice, this occurs more than one time.

function rec( $p, $n ) {
	echo $p;
	if ( $n ) {
		rec( $p . 'x', $n - 1 );
	}
}

function mutualA( $p ) {
	echo $p;
	mutualB( $p );
}

function mutualB( $q ) {
	$r = $q;
	mutualA( $r );
}

function outer( $v ) {
	$w = $v;
	rec( $w, 2 );
	mutualA( $w );
}

outer( $_GET['a'] ); // Caused by 25, 26, 10, 8, 27, 16, 20, 21, 15
