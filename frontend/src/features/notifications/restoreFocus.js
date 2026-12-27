/** Recoloca el foco cuando el control que lo tenía desaparece, sin quitárselo a otro. */
export const restoreFocus = (control, destination) => {
  const { activeElement } = document;

  if (activeElement === control || activeElement === document.body || activeElement === null) {
    destination?.focus();
  }
};
