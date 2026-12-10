const HTML_ENTITIES = {
  '&': '&amp;',
  '<': '&lt;',
  '>': '&gt;',
  '"': '&quot;',
  "'": '&#39;',
}

/**
 * Escape text so it can be placed inside an HTML string as plain text or as a
 * quoted attribute value. Use it for any user-supplied value (a name, a label)
 * that ends up in markup rendered with dangerouslySetInnerHTML.
 *
 * @param {*} value
 * @returns {string}
 */
export const escapeHtml = (value) =>
  String(value ?? '').replace(/[&<>"']/g, (char) => HTML_ENTITIES[char])
