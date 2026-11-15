<?php

function appendUnsafe( &$x ) {
	$y = $_GET['a'];
	// This assignment adds taintedness and also preserves the links of $x, but it must not occur twice in the caused-by
	// lines of $x.
	$x = $x . $y;
}
function test1() {
	$v = $_GET['b'];
	appendUnsafe( $v );
	echo $v; // Caused by 10, 11, 7, 4
}
