<?php

// The by-ref parameter is linked to itself. The line of the temporary variable only has links, and the argument is
// safe at that offset. Thus, the lines of the callee for the argument do not include that line, but the line of the
// assignment must occur only once.

function appendUnsafeViaOffset( &$x ) {
	$y = $x['a'];
	$x = $y . $_GET['a'];
}
function appendUnsafeFromOffset( &$x ) {
	$x = $x['a'] . $_GET['a'];
}
function test1() {
	$w = [ 'a' => 'safe', 'b' => $_GET['b'] ];
	appendUnsafeViaOffset( $w );
	echo $w; // Caused by 16, 9
	$w = [ 'a' => 'safe', 'b' => $_GET['b'] ];
	appendUnsafeFromOffset( $w );
	echo $w; // Caused by 19, 12
}
