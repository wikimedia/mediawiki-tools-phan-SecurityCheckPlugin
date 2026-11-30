<?php

function echoProp( &$properties ) {
	$prop = $properties->foo; // No crash here
	echo $prop; // TODO: no LikelyFalsePositive here
}
$x = (object)[ 'foo' => $_GET['a'] ];
echoProp( $x ); // XSS
