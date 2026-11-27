<?php

// Multiple escapes_ (and onlysafefor_) terms on one line must each clear
// their own taint category.

/**
 * @param-taint $x escapes_html,escapes_sql
 */
function escapeHtmlAndSql( $x ) {
	return $x;
}

/**
 * @param-taint $x exec_sql
 */
function sqlSink( $x ) {
}

/**
 * @param-taint $x exec_shell
 */
function shellSink( $x ) {
}

echo escapeHtmlAndSql( $_GET['a'] ); // Safe: the html taint is cleared
sqlSink( escapeHtmlAndSql( $_GET['a'] ) ); // Safe: the sql taint is cleared
shellSink( escapeHtmlAndSql( $_GET['a'] ) ); // Unsafe: the shell taint is preserved

/**
 * @return-taint onlysafefor_html,onlysafefor_sql
 */
function returnsSafeForHtmlAndSql() {
	return 'safe';
}

echo returnsSafeForHtmlAndSql(); // Safe: the html taint is cleared
sqlSink( returnsSafeForHtmlAndSql() ); // Safe: the sql taint is cleared
shellSink( returnsSafeForHtmlAndSql() ); // Unsafe: the shell taint is preserved
