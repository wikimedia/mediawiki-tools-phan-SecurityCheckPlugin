<?php

// Two return statements on the same line have the same caused-by step. The first return adds the step with its
// inputs. The second return adds the same step again, without inputs. The step must be shown only one time, also
// when the inputs have a path in the order of the flow (for example, the lines in a function that is called).

function passThrough( $x ) {
	$y = $x;
	return $y;
}

function sourceChain( $c ) {
	$y = $_GET['a'];
	$w = $y;
	if ( $c ) { return $w . $_GET['b']; } return $_GET['c'];
}
echo sourceChain( true ); // Caused by 15, 14, 13

function sourceCallChain( $c ) {
	$y = $_GET['a'];
	$w = passThrough( $y );
	if ( $c ) { return $w . $_GET['b']; } return $_GET['c'];
}
echo sourceCallChain( true ); // Caused by 22, 21, 20, 8, 9

function sourceCallChainOnly( $c ) {
	$y = $_GET['a'];
	$w = passThrough( $y );
	if ( $c ) { return $w; } return $_GET['c'];
}
echo sourceCallChainOnly( true ); // Caused by 29, 28, 27, 8, 9
