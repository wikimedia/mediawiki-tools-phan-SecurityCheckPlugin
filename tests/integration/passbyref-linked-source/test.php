<?php

function maybeTaintOrAppend( &$arg ) {
	if ( rand() ) {
		$arg = $_GET['x'];
	} else {
		$arg = $arg . 'x';
	}
}

function testSafeArg() {
	$safe = '';
	maybeTaintOrAppend( $safe );
	echo $safe; // XSS caused by 13, 5
}

function testUnsafeArg() {
	$unsafe = $_GET['y'];
	maybeTaintOrAppend( $unsafe );
	echo $unsafe; // XSS caused by 18, 19, 5, 7
}
