/** Copies text and reports the result through notify(message, tone). */
export function copyText(text, notify, done = 'Copied.') {
    return navigator.clipboard.writeText(text).then(() => notify(done), () => notify('Copying was blocked. Select the text and copy it.', 'error'));
}
