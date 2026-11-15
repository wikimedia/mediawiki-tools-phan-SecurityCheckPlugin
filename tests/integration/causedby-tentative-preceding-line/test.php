<?php

// The lines of $s are preceding lines of the lines where the parameter enters esc() and pass(). The path of esc() is
// not shown, because esc() escapes HTML. Thus, the lines of $s are tentative on this path. A preceding line is added
// only one time, thus the lines of $s are not added again on the path of pass(), and the tentative lines stay.

/**
 * @param-taint $a escapes_html
 */
function esc( $a ) {
	$b = $a;
	return $b;
}

function pass( $a ) {
	$b = $a;
	return $b;
}

$t = $_GET['x'];
$s = $t;
echo esc( $s ) . pass( $s ); // Caused by 21, 20, 16, 17
