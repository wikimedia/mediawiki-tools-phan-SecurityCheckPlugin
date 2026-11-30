<?php

// Taint of single stdClass props

function readFromCast() {
	$o = (object)[ 'safe' => 'x', 'unsafe' => $_GET['a'] ];
	echo $o->safe; // Safe
	echo $o->unsafe; // XSS
	echo $o?->safe; // Safe
	echo $o?->unsafe; // XSS
	echo $o->{'safe'}; // Safe
	$name = $_GET['name'];
	echo $o->$name; // XSS
}

function arrayCastKeepsKeys() {
	$o = (object)[ 'safe' => 'x', 'unsafe' => $_GET['a'] ];
	$arr = (array)$o;
	echo $arr['safe']; // Safe
	echo $arr['unsafe']; // XSS
}

function writeThenRead() {
	$o = new stdClass;
	$o->unsafe = $_GET['a'];
	$o->safe = 'x';
	echo $o->unsafe; // XSS
	echo $o->safe; // Safe
	echo $o; // XSS
}

function writeOverride() {
	$o = (object)[ 'safe' => 'x', 'unsafe' => $_GET['a'] ];
	$o->safe = $o->unsafe;
	echo $o->safe; // XSS
	$o->unsafe = 'x';
	echo $o->unsafe; // Safe
}

function writeNested() {
	$o = new stdClass;
	$o->arr['k'] = $_GET['a'];
	$o->arr['safe'] = 'x';
	echo $o->arr['k']; // XSS
	echo $o->arr['safe']; // Safe
	$arr = [ 'o' => new stdClass ];
	$arr['o']->unsafe = $_GET['a'];
	echo $arr['o']->unsafe; // XSS
}

function writeDynamicName() {
	$o = new stdClass;
	$name = $_GET['name'];
	$o->$name = $_GET['a'];
	echo $o->safe; // XSS
}

function returnProp( stdClass $o ) {
	return $o->unsafe;
}

function returnPropLinks() {
	echo returnProp( (object)[ 'unsafe' => $_GET['a'] ] ); // XSS
	echo returnProp( (object)[ 'unsafe' => 'x', 'other' => $_GET['a'] ] ); // Safe
}

function echoProp( stdClass $o ) {
	echo $o->unsafe; // Caused-by of the issues below
}

function backpropProp() {
	echoProp( (object)[ 'unsafe' => $_GET['a'] ] ); // XSS
	echoProp( (object)[ 'unsafe' => 'x', 'other' => $_GET['a'] ] ); // Safe
}

function foreachRows() {
	$rows = [ (object)[ 'safe' => 'x', 'unsafe' => $_GET['a'] ] ];
	foreach ( $rows as $row ) {
		echo $row->safe; // Safe
		echo $row->unsafe; // XSS
	}
}

class NotStdClass {
	public $safe = 'x';
}

function unionWithClass( bool $cond ) {
	$o = $cond ? new NotStdClass : (object)[ 'safe' => 'x', 'unsafe' => $_GET['a'] ];
	echo $o->safe; // Safe
}

class ClassWithUnsafeProp {
	public $unsafe;

	public function __construct() {
		$this->unsafe = $_GET['a'];
	}
}

function unionWithUnsafeClass( bool $cond ) {
	$o = $cond ? new ClassWithUnsafeProp : (object)[ 'unsafe' => 'x' ];
	echo $o->unsafe; // XSS, caused by the prop of ClassWithUnsafeProp
}

function compoundAssignment() {
	$o = (object)[ 'unsafe' => 'x', 'safe' => 'x' ];
	$o->unsafe .= $_GET['a'];
	$o->safe .= 'y';
	echo $o->unsafe; // XSS
	echo $o->safe; // Safe
}
