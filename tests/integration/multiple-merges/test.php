<?php

// Test caused-by lines for code that merges the same contents multiple times. There is no "best" answer here, but this test
// should verify the absence of excessive repetition and similar bugs.

function testMultipleMerges() {
	$unsafe = returnArgument( $_GET['a'] );
	$arr1 = [];
	foreach ( $unsafe as $part ) {
		$arr2[] = $part;
		$arr1[] = $part;
	}

	$arr2[] = $arr1;

	if ( rand() ) {
		$out = $arr2;
	} else {
		$out = $arr1 . $arr2;
	}

	echo $out;
}

function returnArgument( array $arg ): array {
	return $arg;
}