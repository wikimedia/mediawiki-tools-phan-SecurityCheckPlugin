<?php

// Regression test: the argument of a call already has the lines of an earlier call of the same function. The lines
// of the argument must not become inputs of the lines in the function that they already have as inputs, because this
// makes a cycle and gives the wrong order.

function passThrough( $x ) {
	$y = $x;
	return $y;
}

function test() {
	$a = passThrough( $_GET['a'] );
	$b = passThrough( $a );
	$c = passThrough( passThrough( $b ) );
	echo $c; // Caused by 15, 14, 13, 8, 9
}
