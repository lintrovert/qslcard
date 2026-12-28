// "显示 eQSL" on the received cards page and the card map: shared while the user moves between the two, off again on the
// next visit (never stored).
import { ref } from 'vue'
import { onBeforeRouteLeave } from 'vue-router'

const shown = ref(false)

export function useEqslShown() {
  onBeforeRouteLeave(to => { if (to.path !== '/received' && to.path !== '/card-map') shown.value = false })
  return shown
}
export const receivedPath = () => (shown.value ? '/received.php?eqsl=1' : '/received.php')
