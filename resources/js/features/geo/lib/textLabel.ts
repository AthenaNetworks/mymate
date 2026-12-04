/**
 * Plain text for a Leaflet tooltip or popup. Leaflet puts a string in as HTML, so a device name or
 * a geocoder's place name with markup in it would be run; an element holding a text node is shown
 * as it is.
 */
export function textLabel(text: string): HTMLElement {
    const el = document.createElement('span');
    el.textContent = text;
    return el;
}
