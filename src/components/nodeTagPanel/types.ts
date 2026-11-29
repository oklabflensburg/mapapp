import type { NodeCreationState } from '../../map/nodeCreation'
import type { NodeGroup } from '../../stores/nodeGroups'
import type { NodeEditTarget } from '../../stores/userNodes'

/** HomeView opens the drawer for a node, a relation range, or an accepted placement batch. */
export interface NodeTagPanelProps {
  visible: boolean
  node: NodeEditTarget | null
  relation?: NodeGroup | null
  creation?: NodeCreationState | null
}
