<?php

// The return line of a function must be in the caused-by lines of a preserved variadic parameter, like for a normal
// parameter.

function preserveNormal( $arg ) {
	$x = $arg;
	return $x;
}
function preserveVariadic( ...$args ) {
	$x = $args;
	return $x;
}
function preserveSecondVariadic( $first, ...$rest ) {
	$x = $rest;
	return $x;
}
echo preserveNormal( $_GET['a'] ); // Caused by 7, 8
echo preserveVariadic( $_GET['a'] ); // Caused by 11, 12
echo preserveSecondVariadic( 'safe', $_GET['a'] ); // Caused by 15, 16
