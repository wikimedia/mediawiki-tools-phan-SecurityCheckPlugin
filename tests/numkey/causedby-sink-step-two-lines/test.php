<?php

// A sink step with two locations: the statement (line 12) and the join conditions (line 13). The value of the
// argument goes through the two locations in their order, so the line of the argument (line 10) comes before them, and
// the path from the sink to the argument goes through the two locations.

use Wikimedia\Rdbms\Database;

function unsafeJoinConds( $unsafe ) {
	$x = $unsafe;
	$db = new Database();
	$db->select( 'x', 'x', '', __METHOD__, [],
		[ 't' => [ 'INNER JOIN', [ 1 => $x ] ] ]
	);
}
unsafeJoinConds( $_GET['x'] ); // Caused by: 10, 12, 13
