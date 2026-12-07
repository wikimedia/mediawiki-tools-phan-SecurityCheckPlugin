<?php

// An assignment to an offset of a global variable inside a function. The step of the assignment gets its value only
// from the RHS, not from the earlier lines of the global variable.

function setGlobalOffsets() {
	global $g;
	$g['x'] = $_GET['a'];
	$g['y'] = $_GET['b'];
}

function echoGlobal() {
	global $g;
	echo $g['y']; // Caused by 9
	echo $g; // Caused by 8, 9 (9 does not lead to 8)
}
