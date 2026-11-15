<?php

// Regression test: the by-ref parameter is linked to itself, and the function adds only unknown taint to it. Thus, the
// call has no caused-by line. This must not cause a crash.

function appendUnknown( &$x ) {
	$x = $x . mysql_query( 'x' );
}

function test() {
	$v = $_GET['a'];
	appendUnknown( $v );
	echo $v; // LikelyFalsePositive, because of the unknown taint
}
