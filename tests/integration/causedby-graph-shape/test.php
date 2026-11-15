<?php

// An example of the shape of the graph of caused-by lines.

/**
 * In the lines of this function, the two steps have a forward entry with the links of $p. At the call `wrap( $a )`,
 * the links become taintedness: in the issue, the two steps have a forward entry with taintedness. Also, the lines of
 * the argument (line 15) become preceding lines of the first step.
 */
function wrap( $p ) {
	$r = '<b>' . $p; // In the issue, preceding line: line 15.
	return $r; // Input: line 11. Root.
}

$a = $_GET['a']; // Reverse entry, with taintedness. No inputs: this is a start of the flow.
$b = $_GET['b']; // Reverse entry, with taintedness. No inputs.
$c = $a . $b; // Reverse entry (shown before its inputs). Inputs: lines 15 and 16. Root.
// The concatenation adds no step, so there are two roots: lines 12 and 17, in this order. Line 15 is shown two times,
// because it is on two paths: as a preceding line of line 11, and as an input of line 17.
echo wrap( $a ) . $c; // Caused by: 15, 11, 12, 17, 15, 16
