export function installNotificationDismissal(root: HTMLElement, trigger: HTMLButtonElement, close: () => void, doc: Document = document) {
  const escape = (event: KeyboardEvent) => { if (event.key === 'Escape') { event.preventDefault(); event.stopPropagation(); close(); trigger.focus({ preventScroll: true }) } }
  const outside = (event: PointerEvent) => { if (!root.contains(event.target as Node)) close() }
  doc.addEventListener('keydown', escape)
  doc.addEventListener('pointerdown', outside)
  return () => { doc.removeEventListener('keydown', escape); doc.removeEventListener('pointerdown', outside) }
}
