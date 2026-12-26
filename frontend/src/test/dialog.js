// jsdom no implementa la apertura modal. El foco contenido y la tecla Escape
// reales se comprueban en Playwright.
export const installDialogPolyfill = () => {
  HTMLDialogElement.prototype.showModal ??= function showModal() {
    this.returnFocusTo = document.activeElement;
    this.open = true;
    this.querySelector('button')?.focus();
  };
  HTMLDialogElement.prototype.close ??= function close() {
    if (!this.open) return;
    this.open = false;
    this.returnFocusTo?.focus();
    this.dispatchEvent(new Event('close'));
  };
};

export const pressEscape = (dialog) => {
  if (dialog.dispatchEvent(new Event('cancel', { cancelable: true }))) {
    dialog.close();
  }
};
