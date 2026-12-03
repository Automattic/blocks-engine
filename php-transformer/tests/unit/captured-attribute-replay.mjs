import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const [entranceScript, choiceScript, entranceName] = JSON.parse(readFileSync(0, 'utf8'));

// Exercise the emitted runtimes without a browser or any executable attribute values.
function element(initial) {
    const attributes = new Map(Object.entries(initial));
    const listeners = {};
    const style = new Map();
    const updateClass = (token, add) => {
        const tokens = new Set((attributes.get('class') || '').split(/\s+/).filter(Boolean));
        if (add) tokens.add(token);
        else tokens.delete(token);
        attributes.set('class', [...tokens].join(' '));
    };
    return {
        dataset: {},
        style: {
            getPropertyValue: name => style.get(name) || '',
            getPropertyPriority: () => '',
            setProperty: (name, value) => style.set(name, value),
            removeProperty: name => style.delete(name),
        },
        classList: { add: token => updateClass(token, true), remove: token => updateClass(token, false) },
        closest() { return this; },
        getClientRects: () => [{}],
        getAttribute: name => attributes.get(name.toLowerCase()) ?? null,
        setAttribute: (name, value) => attributes.set(name.toLowerCase(), String(value)),
        removeAttribute: name => attributes.delete(name.toLowerCase()),
        addEventListener: (name, listener) => { listeners[name] = listener; },
        dispatch: (name, event) => listeners[name](event),
    };
}

function replayEntrance(node, poses, reduced = false) {
    let intersect;
    function IntersectionObserver(callback) {
        intersect = () => callback([{ isIntersecting: true }]);
        this.observe = this.unobserve = () => {};
    }
    node.setAttribute(entranceName, JSON.stringify({ attributes: poses, threshold: [0] }));
    runInNewContext(entranceScript, {
        document: { readyState: 'complete', documentElement: element({}), querySelectorAll: () => [node] },
        matchMedia: () => ({ matches: reduced, addEventListener() {} }),
        window: { IntersectionObserver }, IntersectionObserver,
        getComputedStyle: () => ({}),
    });
    return intersect;
}

function activateChoice(node, attributes, event = 'click') {
    const group = element({ 'data-blocks-engine-choice-config': JSON.stringify({ states: [
        { selectedIndex: 0, bindings: [{ choiceIndex: 0, nodes: [{ path: [], attributes }] }] },
    ] }) });
    group.querySelectorAll = () => [node];
    group.contains = target => target === node;
    runInNewContext(choiceScript, {
        document: { readyState: 'complete', querySelectorAll: () => [group] },
        HTMLInputElement: class {},
    });
    group.dispatch(event, { target: node, key: 'ArrowRight', preventDefault() {} });
}

const blockedNames = ['onclick', 'onLoad', 'href', 'src', 'srcdoc', 'action', 'formaction', 'xlink:href', 'id', 'data-blocks-engine-test', 'DATA-BLOCKS-ENGINE-TEST', 'aria-', 'data-bad name'];
for (const name of blockedNames) {
    test(`does not replay ${name} in either runtime`, () => {
        const entrance = element({});
        const enter = replayEntrance(entrance, { [name]: { before: 'before', after: 'after' } });
        const pending = entrance.getAttribute(name);
        enter();
        const choice = element({});
        activateChoice(choice, { [name]: 'selected' });
        assert.deepEqual([pending, entrance.getAttribute(name), choice.getAttribute(name)], [null, null, null]);
    });
}

for (const value of [[], {}, 0, false]) {
    test(`does not coerce ${JSON.stringify(value)} in either runtime`, () => {
        const entrance = element({ class: 'compiled', 'data-state': 'saved' });
        replayEntrance(entrance, { class: { before: 'pending', after: value }, 'data-state': { before: value, after: 'done' } }, true);
        const choice = element({ class: 'compiled', 'aria-selected': 'false' });
        activateChoice(choice, { class: value, 'aria-selected': value });
        assert.deepEqual([entrance.getAttribute('class'), entrance.getAttribute('data-state'), choice.getAttribute('class'), choice.getAttribute('aria-selected')], ['compiled', 'saved', 'compiled', 'false']);
    });
}

for (const pose of [null, [], 'pending', { after: 'done' }]) {
    test(`ignores malformed entrance pose ${JSON.stringify(pose)} without dropping valid poses`, () => {
        const entrance = element({ 'data-state': 'saved' });
        replayEntrance(entrance, { 'data-state': pose, 'aria-hidden': { before: 'true', after: 'false' } }, true);
        assert.deepEqual([entrance.getAttribute('data-state'), entrance.getAttribute('aria-hidden')], ['saved', 'false']);
    });
}

test('replays entrance class deltas and removes attributes with null poses', () => {
    const node = element({ class: 'compiled reveal done' });
    const enter = replayEntrance(node, { class: { before: 'reveal pending', after: 'reveal done' }, hidden: { before: '', after: null }, 'data-state': { before: null, after: 'done' } });
    assert.deepEqual([node.getAttribute('class'), node.getAttribute('hidden'), node.getAttribute('data-state')], ['compiled reveal pending', '', null]);
    enter();
    assert.deepEqual([node.getAttribute('class'), node.getAttribute('hidden'), node.getAttribute('data-state')], ['compiled reveal done', null, 'done']);
});

test('choice keyboard selection replays presentation and native state', () => {
    const node = element({ class: 'inactive', 'data-state': 'saved' });
    const bindings = { class: 'active', style: 'color:green', 'aria-selected': 'true', 'data-state': null, disabled: '', checked: '', selected: '', tabindex: '-1' };
    activateChoice(node, bindings, 'keydown');
    for (const [name, value] of Object.entries(bindings)) assert.equal(node.getAttribute(name), value, name);
    assert.equal(node.getAttribute('data-blocks-engine-choice-active'), 'true');
});
