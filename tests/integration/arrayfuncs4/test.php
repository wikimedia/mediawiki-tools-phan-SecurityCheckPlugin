<?php

$safeKeysSafeVals = [ 'foo', 'bar' => 'baz' ];
$safeKeysUnsafeVals = [ $_GET['a'], 'bar' => $_GET['b'] ];
$unsafeKeysSafeVals = [ $_GET['a'] => 'foo' ];
$unsafeKeysUnsafeVals = [ $_GET['a'] => $_GET['b'] ];
$unknownBool = (bool)rand();

// array_reverse, whole array

echo array_reverse( $safeKeysSafeVals ); // Safe
foreach ( array_reverse( $safeKeysSafeVals ) as $k => $v ) {
	echo $k; // Safe
	echo $v; // Safe
}
echo array_reverse( $safeKeysSafeVals, false ); // Safe
foreach ( array_reverse( $safeKeysSafeVals, false ) as $k => $v ) {
	echo $k; // Safe
	echo $v; // Safe
}
echo array_reverse( $safeKeysSafeVals, true ); // Safe
foreach ( array_reverse( $safeKeysSafeVals, true ) as $k => $v ) {
	echo $k; // Safe
	echo $v; // Safe
}
echo array_reverse( $safeKeysSafeVals, $unknownBool ); // Safe
foreach ( array_reverse( $safeKeysSafeVals, $unknownBool ) as $k => $v ) {
	echo $k; // Safe
	echo $v; // Safe
}

echo array_reverse( $safeKeysUnsafeVals ); // Unsafe
foreach ( array_reverse( $safeKeysUnsafeVals ) as $k => $v ) {
	echo $k; // Safe
	echo $v; // Unsafe
}
echo array_reverse( $safeKeysUnsafeVals, false ); // Unsafe
foreach ( array_reverse( $safeKeysUnsafeVals, false ) as $k => $v ) {
	echo $k; // Safe
	echo $v; // Unsafe
}
echo array_reverse( $safeKeysUnsafeVals, true ); // Unsafe
foreach ( array_reverse( $safeKeysUnsafeVals, true ) as $k => $v ) {
	echo $k; // Safe
	echo $v; // Unsafe
}
echo array_reverse( $safeKeysUnsafeVals, $unknownBool ); // Unsafe
foreach ( array_reverse( $safeKeysUnsafeVals, $unknownBool ) as $k => $v ) {
	echo $k; // Safe
	echo $v; // Unsafe
}

echo array_reverse( $unsafeKeysSafeVals ); // Unsafe
foreach ( array_reverse( $unsafeKeysSafeVals ) as $k => $v ) {
	echo $k; // Unsafe
	echo $v; // Safe
}
echo array_reverse( $unsafeKeysSafeVals, false ); // Unsafe
foreach ( array_reverse( $unsafeKeysSafeVals, false ) as $k => $v ) {
	echo $k; // Unsafe
	echo $v; // Safe
}
echo array_reverse( $unsafeKeysSafeVals, true ); // Unsafe
foreach ( array_reverse( $unsafeKeysSafeVals, true ) as $k => $v ) {
	echo $k; // Unsafe
	echo $v; // Safe
}
echo array_reverse( $unsafeKeysSafeVals, $unknownBool ); // Unsafe
foreach ( array_reverse( $unsafeKeysSafeVals, $unknownBool ) as $k => $v ) {
	echo $k; // Unsafe
	echo $v; // Safe
}

echo array_reverse( $unsafeKeysUnsafeVals ); // Unsafe
foreach ( array_reverse( $unsafeKeysUnsafeVals ) as $k => $v ) {
	echo $k; // Unsafe
	echo $v; // Unsafe
}
echo array_reverse( $unsafeKeysUnsafeVals, false ); // Unsafe
foreach ( array_reverse( $unsafeKeysUnsafeVals, false ) as $k => $v ) {
	echo $k; // Unsafe
	echo $v; // Unsafe
}
echo array_reverse( $unsafeKeysUnsafeVals, true ); // Unsafe
foreach ( array_reverse( $unsafeKeysUnsafeVals, true ) as $k => $v ) {
	echo $k; // Unsafe
	echo $v; // Unsafe
}
echo array_reverse( $unsafeKeysUnsafeVals, $unknownBool ); // Unsafe
foreach ( array_reverse( $unsafeKeysUnsafeVals, $unknownBool ) as $k => $v ) {
	echo $k; // Unsafe
	echo $v; // Unsafe
}

// array_reverse, known keys

// String keys are always preserved.
$unsafeStringKey = [ 'foo', 'safe' => 'bar', 'unsafe' => $_GET['a'] ];

$rev = array_reverse( $unsafeStringKey );
echo $rev[0]; // Safe
echo $rev['safe']; // Safe
echo $rev['unsafe']; // Unsafe
$rev = array_reverse( $unsafeStringKey, false );
echo $rev[0]; // Safe
echo $rev['safe']; // Safe
echo $rev['unsafe']; // Unsafe
$rev = array_reverse( $unsafeStringKey, true );
echo $rev[0]; // Safe
echo $rev['safe']; // Safe
echo $rev['unsafe']; // Unsafe
$rev = array_reverse( $unsafeStringKey, $unknownBool );
echo $rev[0]; // Safe
echo $rev['safe']; // Safe
echo $rev['unsafe']; // Unsafe

// Integer keys are preserved only if the second argument is true.
$unsafeIntKey = [ $_GET['a'], 'foo', 'safe' => 'bar' ];

$rev = array_reverse( $unsafeIntKey );
echo $rev[0]; // Unsafe
echo $rev[1]; // Unsafe
echo $rev['safe']; // TODO: Safe (the taintedness of unknown keys is added to every known key)
$rev = array_reverse( $unsafeIntKey, false );
echo $rev[0]; // Unsafe
echo $rev[1]; // Unsafe
echo $rev['safe']; // TODO: Safe (the taintedness of unknown keys is added to every known key)
$rev = array_reverse( $unsafeIntKey, true );
echo $rev[0]; // Unsafe
echo $rev[1]; // Safe
echo $rev['safe']; // Safe
$rev = array_reverse( $unsafeIntKey, $unknownBool );
echo $rev[0]; // Unsafe
echo $rev[1]; // Safe
echo $rev['safe']; // Safe
