// State of the shared photo viewer (components/PhotoViewer.vue).
import { reactive } from 'vue'

export interface ViewerImage { id: number | string }
export const viewer = reactive({ open: false, images: [] as ViewerImage[], index: 0 })
export function showPhotos(images: ViewerImage[], index = 0) { viewer.images = images; viewer.index = index; viewer.open = true }
