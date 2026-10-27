<?php

// Return statements are only described in caused-by lines when another step is on the same line.

function returnUnsafe() {
	$x = $_GET['a'];
	return $x; // Not described: no other step on this line
}
echo returnUnsafe(); // Caused by 7, 6

function writeUnsafeByRef( &$out ) {
	$out = $_GET['b'];
	return '';
}
function returnWithByRefCall() {
	return writeUnsafeByRef( $o ) . $o; // Described: the call to writeUnsafeByRef() is on the same line
}
echo returnWithByRefCall(); // Caused by 16 (return), 16 (call), 12
