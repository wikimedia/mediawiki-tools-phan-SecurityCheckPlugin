<?php

// Assignments are only described in caused-by lines when another step is on the same line.

function assignOnly() {
	$x = $_GET['a']; // Not described: no other step on this line
	echo $x; // Caused by 6
}

function writeUnsafeByRef( &$out ) {
	$out = $_GET['b'];
	return '';
}
function assignWithByRefCall() {
	$y = writeUnsafeByRef( $o ) . $o; // Described: the call to writeUnsafeByRef() is on the same line
	echo $y; // Caused by 15 (assignment), 15 (call), 11
}
