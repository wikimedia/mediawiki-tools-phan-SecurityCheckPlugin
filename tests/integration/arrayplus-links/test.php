<?php

function arrayPlusAndExecUnsafeWithAssignOp( $data ) {
	$defaultData = [
		'safe' => '',
		'unsafe' => '',
	];

	$data += $defaultData;
	echo $data['unsafe'];
}

arrayPlusAndExecUnsafeWithAssignOp( [ 'unsafe' => $_GET['x'] ] ); // XSS caused by 10 (not 9)
arrayPlusAndExecUnsafeWithAssignOp( [ 'safe' => $_GET['x'] ] ); // Safe
arrayPlusAndExecUnsafeWithAssignOp( [ 'somethingelse' => $_GET['x'] ] ); // Safe

function arrayPlusAndExecUnsafeWithFullAssignment( $data ) {
	$defaultData = [
		'safe' => '',
		'unsafe' => '',
	];

	$local = $data + $defaultData;
	echo $local['unsafe'];
}

arrayPlusAndExecUnsafeWithFullAssignment( [ 'unsafe' => $_GET['x'] ] ); // XSS caused by 23, 24
arrayPlusAndExecUnsafeWithFullAssignment( [ 'safe' => $_GET['x'] ] ); // Safe
arrayPlusAndExecUnsafeWithFullAssignment( [ 'somethingelse' => $_GET['x'] ] ); // Safe

function arrayPlusParamOnRightWithAssignOp( $par ) {
	$local = [ 'safe' => '' ];
	$local += [ 'safe' => $par, 'other' => $par ];
	echo $local['safe'];
}

arrayPlusParamOnRightWithAssignOp( $_GET['x'] ); // Safe, the left offset replaces the right offset

function arrayPlusParamOnRightWithAssignOpOther( $par ) {
	$local = [ 'safe' => '' ];
	$local += [ 'safe' => $par, 'other' => $par ];
	echo $local['other'];
}

arrayPlusParamOnRightWithAssignOpOther( $_GET['x'] ); // XSS caused by 41, 42

function arrayPlusParamOnRightWithBinaryOp( $par ) {
	$local = [ 'safe' => '' ] + [ 'safe' => $par, 'other' => $par ];
	echo $local['safe'];
}

arrayPlusParamOnRightWithBinaryOp( $_GET['x'] ); // Safe, the left offset replaces the right offset

function arrayPlusParamOnRightReturned( $par ) {
	$local = [ 'safe' => '' ] + [ 'safe' => $par, 'other' => $par ];
	return $local['safe'];
}

echo arrayPlusParamOnRightReturned( $_GET['x'] ); // Safe, the left offset replaces the right offset

function arrayPlusParamOnRightReturnedOther( $par ) {
	$local = [ 'safe' => '' ] + [ 'safe' => $par, 'other' => $par ];
	return $local['other'];
}

echo arrayPlusParamOnRightReturnedOther( $_GET['x'] ); // XSS caused by 62, 63

function arrayPlusRightLinesWithAssignOp( $par ) {
	$r = [ 'safe' => $par ];
	$local = [ 'safe' => '' ];
	$local += $r;
	$local['other'] = $par;
	return $local;
}
echo arrayPlusRightLinesWithAssignOp( $_GET['x'] ); // XSS caused by 72, 73 (not 69: line 71 replaces its offset)

function arrayPlusRightLinesWithBinaryOp( $par ) {
	$r = [ 'safe' => $par ];
	$local = [ 'safe' => '' ] + $r;
	$local['other'] = $par;
	return $local;
}
echo arrayPlusRightLinesWithBinaryOp( $_GET['x'] ); // XSS caused by 80, 81 (not 78: line 79 replaces its offset)

function arrayPlusRightLinesSink( $par ) {
	$r = [ 'safe' => $par ];
	$local = [ 'safe' => '' ] + $r;
	$local['other'] = $par;
	echo $local;
}
arrayPlusRightLinesSink( $_GET['x'] ); // XSS caused by 88, 89 (not 86: line 87 replaces its offset)

function arrayPlusRightLinesOtherOffset( $par ) {
	$r = [ 'safe' => $par, 'other' => $par ];
	$local = [ 'safe' => '' ] + $r;
	return $local;
}
echo arrayPlusRightLinesOtherOffset( $_GET['x'] ); // XSS caused by 94, 95, 96
