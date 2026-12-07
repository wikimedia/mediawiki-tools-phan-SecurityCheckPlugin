<?php

namespace CausedByReplacedOffset;

// An assignment to a known offset of a local variable replaces the taint of the offset. The earlier lines of the
// variable lose the taint of the offset in their entries, so the step of the replaced value is not in the caused-by
// lines. For $c, line 17 is correct: the own taint of $c applies to every offset, also after line 19.

( static function () {
	$a = [];
	$a['u'] = $_GET['x'];
	$a['u'] = $_GET['y'];
	echo $a['u']; // Caused by 12 (not 11)
	$b = [ 'u' => $_GET['x'] ];
	$b['u'] = $_GET['y'];
	echo $b['u']; // Caused by 15 (not 14)
	$c = $_GET['x'];
	$c[$_GET['k']] = 'safe';
	$c['u'] = $_GET['y'];
	echo $c['u']; // Caused by 17, 19 (TODO ideally shouldn't have 17)
} )();

function nestedKeys() {
	$a = [];
	$a['x']['u'] = $_GET['x'];
	$a['x']['v'] = $_GET['z'];
	$a['x']['u'] = $_GET['y'];
	echo $a['x']['u']; // Caused by 27
	echo $a['x']['v']; // Caused by 26
}

function unknownKeys( $k ) {
	$a = [];
	$a[$k] = $_GET['x'];
	$a[$k] = $_GET['y'];
	echo $a[$k]; // Caused by 34, 35: an unknown key replaces nothing
	$b = [];
	$b[$k]['u'] = $_GET['x'];
	$b[$k]['u'] = $_GET['y'];
	echo $b[$k]['u']; // Caused by 38, 39
	$c = [];
	$c['u'] = $_GET['x'];
	$c[$k] = 'safe';
	echo $c['u']; // Caused by 42
}

function literalWithTwoKeys() {
	$a = [ 'u' => $_GET['x'], 'v' => $_GET['z'] ];
	$a['u'] = $_GET['y'];
	echo $a['u']; // Caused by 49
	echo $a['v']; // Caused by 48
}

function wholeArray() {
	$a = [];
	$a['v'] = $_GET['x'];
	$a['u'] = $_GET['z'];
	$a['u'] = $_GET['y'];
	echo $a; // Caused by 56, 58
}

function selfRead() {
	$a = [];
	$a['u'] = $_GET['x'];
	$a['u'] = $a['u'] . $_GET['y'];
	echo $a['u']; // Caused by 65, 64
}

function paramLinks( $p, $q ) {
	$a = [];
	$a['u'] = $p;
	$a['u'] = $q;
	return $a;
}
echo paramLinks( $_GET['x'], $_GET['y'] )['u']; // Caused by 72, 73

function selfReadWithOtherKey() {
	// Line 79 is in the current lines of $a (with the key v) and in the lines of the RHS (with the key u)
	$a = [ 'u' => $_GET['x'], 'v' => $_GET['z'] ];
	$a['u'] = $a['u'] . $_GET['y'];
	echo $a['u']; // Caused by 80, 79
	echo $a['v']; // Caused by 79
	echo $a; // Caused by 80, 79
}
