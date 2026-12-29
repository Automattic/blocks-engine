import type { DefaultTreeAdapterTypes } from 'parse5';

export type Element = DefaultTreeAdapterTypes.Element;
export type Node = DefaultTreeAdapterTypes.Node;

export const isElement = (node: Node): node is Element => 'tagName' in node;
export const attr = (element: Element, name: string) =>
  element.attrs.find((each) => each.name === name)?.value;
export const elementsOf = (node: Element): Element[] => node.childNodes.filter(isElement);
export const classesOf = (element: Element) =>
  (attr(element, 'class') ?? '').split(/\s+/u).filter(Boolean);
