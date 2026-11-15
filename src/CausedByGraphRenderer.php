<?php declare( strict_types=1 );

namespace SecurityCheckPlugin;

use Closure;

/**
 * Stateful object that turns a CausedByLines graph into a list of steps, in the order to show them.
 *
 * This first builds a list of steps by starting a visit from each root, in order, against the flow: from a node to its
 * inputs and preceding lines. For each node:
 *  - An entry is relevant if $isRelevant returns true for its taintedness. A node without a relevant entry adds no
 *    step to the list, but its inputs and preceding lines are still visited.
 *  - With a relevant reverse entry, the step is added before its inputs. With a relevant forward entry, the step is
 *    added after its inputs. With the two entries, the step is added before its inputs, and then again after its inputs
 *    only if they added forward steps (see addNode()).
 *  - The preceding lines are added immediately before the step, so that they are next to the step where their
 *    value enters. Each preceding line is added only once, also when more than one node has it.
 *  - A node that has more than one path to a root is added once for each path.
 *  - The visit stops at a node that is already on the current path (i.e. if a cycle is detected), and when it reaches
 *    MAX_NODE_VISITS.
 * Then, it cleans the list:
 *  - A step is marked "tentative" if no node between it and the root on its path has a relevant entry. On this path,
 *    the list does not show where the value of the step goes, so the step alone gives little information. A root step
 *    is always tentative. A tentative step is then removed if the list has the same step elsewhere not marked as
 *    tentative, because that copy also shows where the value goes. Otherwise, if it's the only copy, it is kept.
 *    For example, in the test suppressbackprop/testNoSuppress.php, the constructor assigns a parameter to a property
 *    (line 8), and other methods use the property in sinks of different types. For the XSS issue, the visit adds line 8
 *    on the path of each sink. However, only the sink of the echo (line 12) is relevant, so the other copies of line 8
 *    are marked tentative and then removed. So, the final shown list is (8, 12).
 *  - If a step is listed twice in a row, only one copy is kept.
 *  - Only the first MAX_FINAL_STEPS steps are kept.
 */
class CausedByGraphRenderer {
	/**
	 * Maximum number of node visits when the list is built. Note that a node that is on more than one path is visited
	 * (and counted) once for each path.
	 */
	private const MAX_NODE_VISITS = 10000;
	/**
	 * Maximum number of steps in the final list. The graph has a limited number of nodes, but a node is shown once for
	 * each path, so the list can be much longer than the graph. For example, in `$b = $a; $c = $a; $d = $b . $c;`, the
	 * graph has a diamond with two paths go from $d to $a, so the lines of $a are shown twice. Each diamond in a chain
	 * of diamonds doubles the number of paths, so the length of the list increases exponentially and this limit aims to
	 * mitigate that.
	 */
	private const MAX_FINAL_STEPS = 500;

	/** @var list<CausedByStep> */
	private array $list = [];
	/** @var array<int,true> Nodes in the current path, to detect cycles */
	private array $onPath = [];
	private int $visitBudget = self::MAX_NODE_VISITS;
	/**
	 * Preceding lines that are already visited.
	 * @var array<int,true>
	 */
	private array $visitedPrecedingLines = [];
	/**
	 * Indexes in $list of the tentative steps.
	 * @var array<int,true>
	 */
	private array $tentative = [];

	/**
	 * @param array<int,CausedByNode> $nodes
	 * @param list<int> $roots
	 * @param Closure(Taintedness):bool $isRelevant Whether an entry with the given taintedness must be shown
	 */
	public function __construct(
		private readonly array $nodes,
		private readonly array $roots,
		private readonly Closure $isRelevant
	) {
	}

	/**
	 * @return list<CausedByStep>
	 */
	public function getSteps(): array {
		foreach ( $this->roots as $rootID ) {
			$this->addNode( $rootID, false );
		}
		return $this->getCleanedList();
	}

	/**
	 * Returns a copy of the list without useless steps, and with at most MAX_FINAL_STEPS steps.
	 *
	 * @return list<CausedByStep>
	 */
	private function getCleanedList(): array {
		$notTentative = [];
		foreach ( $this->list as $i => $step ) {
			if ( !isset( $this->tentative[$i] ) ) {
				$notTentative[$step->getID()] = true;
			}
		}

		$ret = [];
		$prevStep = null;
		foreach ( $this->list as $i => $step ) {
			$isUseless = isset( $this->tentative[$i] ) && isset( $notTentative[$step->getID()] );
			if ( !$isUseless && $step !== $prevStep ) {
				$ret[] = $step;
				$prevStep = $step;
				if ( count( $ret ) >= self::MAX_FINAL_STEPS ) {
					break;
				}
			}
		}
		return $ret;
	}

	/**
	 * Add $step to the list. If no node between $step and the root on its path has a relevant entry, $step is
	 * tentative.
	 */
	private function addStep( CausedByStep $step, bool $hasRelevantAfter ): void {
		$this->list[] = $step;
		if ( !$hasRelevantAfter ) {
			$this->tentative[array_key_last( $this->list )] = true;
		}
	}

	/**
	 * @param int $id
	 * @param bool $hasRelevantAfter Whether a node between this node and the root on the current path has a relevant
	 *   entry
	 * @return bool Whether the list got steps in the order of the flow for this node or one of its inputs: a step from
	 *   a forward entry, after at least one step that its inputs or preceding lines added.
	 */
	private function addNode( int $id, bool $hasRelevantAfter ): bool {
		if ( isset( $this->onPath[$id] ) || $this->visitBudget <= 0 ) {
			return false;
		}
		$this->visitBudget--;
		$node = $this->nodes[$id];
		$step = $node->step;
		$reverse = $node->getReverseEntry();
		$forward = $node->getForwardEntry();
		$this->onPath[$id] = true;
		$showReverse = $reverse && ( $this->isRelevant )( $reverse->taintedness );
		$showForward = $forward && ( $this->isRelevant )( $forward->taintedness );
		// For inputs and preceding lines, the current node is also between them and the root.
		$inputsHaveRelevantAfter = $hasRelevantAfter || $showReverse || $showForward;
		if ( $showReverse ) {
			// The preceding lines come immediately before the step.
			$addedInFlowOrder = $this->addPrecedingLines( $node, $inputsHaveRelevantAfter );
			$this->addStep( $step, $hasRelevantAfter );
			$inputsAddedInFlowOrder = $this->addInputs( $node, $inputsHaveRelevantAfter );
			// If both entries are relevant, show the step again in the "forward" position only if the list got input
			// steps in the order of the flow after the step: these steps are a path, and the step is the end of the
			// path. Otherwise, the inputs are only in the reverse order, and the step shows no new information.
			if ( $showForward && $inputsAddedInFlowOrder ) {
				$this->addStep( $step, $hasRelevantAfter );
			}
			$addedInFlowOrder = $addedInFlowOrder || $inputsAddedInFlowOrder;
		} else {
			$countBeforeInputs = count( $this->list );
			$addedInFlowOrder = $this->addInputs( $node, $inputsHaveRelevantAfter );
			// The preceding lines come immediately before the step, so after the inputs for the forward entry.
			$addedInFlowOrder = $this->addPrecedingLines( $node, $inputsHaveRelevantAfter ) || $addedInFlowOrder;
			if ( $showForward ) {
				// The step comes after any steps that its inputs and preceding lines added. If they added a step, in
				// any order, the list now has steps in the order of the flow.
				// This can't just use $addedInFlowOrder as it might still be false (e.g. if steps were added in the
				// reverse order of the flow, or if just a single step was added).
				$addedInFlowOrder = count( $this->list ) > $countBeforeInputs;
				$this->addStep( $step, $hasRelevantAfter );
			}
		}
		unset( $this->onPath[$id] );
		return $addedInFlowOrder;
	}

	/**
	 * Add the inputs of $node to the list.
	 *
	 * @return bool Whether the list got steps in the order of the flow
	 */
	private function addInputs( CausedByNode $node, bool $hasRelevantAfter ): bool {
		$addedInFlowOrder = false;
		foreach ( $node->getInputs() as $inputID ) {
			$addedInFlowOrder = $this->addNode( $inputID, $hasRelevantAfter ) || $addedInFlowOrder;
		}
		return $addedInFlowOrder;
	}

	/**
	 * Add the preceding lines of $node to the list. Each preceding line is added only one time, across all nodes.
	 * For example, if a function has more than one parameter entry line, the argument lines are preceding lines of each
	 * entry. Without this rule, the argument lines would be shown once for each entry line.
	 * So, a preceding line is added only on the first path that visits it, and only that path decides whether it is
	 * tentative: if the line is tentative in that path, it will be marked as such even if it wouldn't be tentative
	 * in another path that is visited later. So, the clean-up still keeps the line, since there's just one copy. It's
	 * removed only if the same step is also a non-tentative input on another path.
	 *
	 * @return bool Whether the list got steps in the order of the flow
	 */
	private function addPrecedingLines( CausedByNode $node, bool $hasRelevantAfter ): bool {
		$addedInFlowOrder = false;
		foreach ( $node->getPrecedingLines() as $precedingID ) {
			if ( !isset( $this->visitedPrecedingLines[$precedingID] ) ) {
				$this->visitedPrecedingLines[$precedingID] = true;
				$addedInFlowOrder = $this->addNode( $precedingID, $hasRelevantAfter ) || $addedInFlowOrder;
			}
		}
		return $addedInFlowOrder;
	}
}
