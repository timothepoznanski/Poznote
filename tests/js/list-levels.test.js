'use strict';

// Tab, Shift+Tab and Enter on the items of nested lists in the source view of
// a Markdown note (lettered-list.js and list-numbers.js of
// build/markdown-editor/src, PR #1914), run on the editor's bundle without a
// browser. In each case, | is the caret.

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const BUNDLE = path.join(__dirname, '..', '..', 'src', 'public', 'js', 'codemirror-dist', 'markdown-codemirror.iife.js');

// (the bundle only looks at these when it is loaded)
const element = () => ({ style: {}, setAttribute() {}, appendChild() {}, classList: { add() {} } });
const page = {
    console, setTimeout, clearTimeout,
    navigator: { userAgent: '', vendor: '', platform: '', maxTouchPoints: 0 },
    document: { documentElement: element(), body: element(), createElement: element, addEventListener() {} },
    addEventListener() {}
};
page.window = page;
vm.createContext(page);
vm.runInContext(fs.readFileSync(BUNDLE, 'utf8'), page, { filename: BUNDLE });

function press(lines, ...keys) {
    const text = lines.join('\n');
    const caret = text.indexOf('|');
    const after = [...page.PoznoteMarkdownCodeMirror.editListsInText(text.replace('|', ''), caret, caret, keys, true)];
    return after[after.length - 1].split('\n');
}

const CODE = ['```python', 'def f():', '    return 1', '```'];

test('a code block that follows a list is not part of its last item', () => {
    assert.deepStrictEqual(press(['1. a', '    1.1. b|', '', ...CODE], 'Shift-Tab'), ['1. a', '2. b', '', ...CODE]);
    assert.deepStrictEqual(press(['1. a', '2. b|', ...CODE], 'Tab'), ['1. a', '    1.1. b', ...CODE]);
});

test('a code block in an item moves with it, and keeps its own indentation', () => {
    const inside = by => CODE.map(line => ' '.repeat(by) + line);
    assert.deepStrictEqual(press(['1. a', '2. b|', ...inside(4)], 'Tab'), ['1. a', '    1.1. b', ...inside(8)]);
    assert.deepStrictEqual(press(['1. a', '2. b|', ...inside(4)], 'Tab', 'Shift-Tab'), ['1. a', '2. b', ...inside(4)]);
});

test('only the list of the item is renumbered', () => {
    assert.deepStrictEqual(
        press(['12. x', '13. y', '', 'Text', '', '1. a', '    1.1. b', '    1.2. c|', '2. d', '', 'Text', '', '7. z'], 'Shift-Tab'),
        ['12. x', '13. y', '', 'Text', '', '1. a', '    1.1. b', '2. c', '3. d', '', 'Text', '', '7. z']);
    assert.deepStrictEqual(press(['12. x', '13. y|', '14. z'], 'Tab'), ['12. x', '    12.1. y', '13. z']);
});

test('a list in a quote stays in it', () => {
    assert.deepStrictEqual(press(['> 1. a', '>     1.1. b', '>     1.2. c|'], 'Tab'), ['> 1. a', '>     1.1. b', '>         1.1.1. c']);
    assert.deepStrictEqual(press(['> 1. a', '>     1.1. b', '>     1.2. c|'], 'Shift-Tab'), ['> 1. a', '>     1.1. b', '> 2. c']);
});

test('the first item of a list has nothing to go under', () => {
    assert.deepStrictEqual(press(['1. a|', '2. b'], 'Tab'), ['1. a', '2. b']);
});

test('an item takes what is nested in it along', () => {
    assert.deepStrictEqual(
        press(['1. a', '    1.1. b', '2. c|', '    2.1. d', '3. e'], 'Tab'),
        ['1. a', '    1.1. b', '    1.2. c', '        1.2.1. d', '2. e']);
    assert.deepStrictEqual(
        press(['1. a', '    1.1. b', '    1.2. c|', '        1.2.1. d', '2. e', '    2.1. f'], 'Shift-Tab'),
        ['1. a', '    1.1. b', '2. c', '    2.1. d', '3. e', '    3.1. f']);
    assert.deepStrictEqual(press(['1) a', '2) b|', '3) c'], 'Tab', 'Shift-Tab'), ['1) a', '2) b', '3) c']);
});

test('Enter on an empty nested item brings it one level up', () => {
    assert.deepStrictEqual(
        press(['1. a', '    1.1. b|', '2. c', '    2.1. d'], 'Enter', 'Enter'),
        ['1. a', '    1.1. b', '2. ', '3. c', '    3.1. d']);
    assert.deepStrictEqual(press(['- a', '    - b|', '- c'], 'Enter', 'Enter'), ['- a', '    - b', '- ', '- c']);
    assert.deepStrictEqual(press(['- [ ] a', '    - [ ] b|'], 'Enter', 'Enter'), ['- [ ] a', '    - [ ] b', '- [ ] ']);
    assert.deepStrictEqual(press(['a. x', '    i. y|', 'b. z'], 'Enter', 'Enter'), ['a. x', '    i. y', 'b. ', 'c. z']);
});

test('a list of another kind next to a nested "1.1." is a list of its own', () => {
    assert.deepStrictEqual(
        press(['1. a', '    1.1. b', '    a. c', '    b. d|'], 'Enter'),
        ['1. a', '    1.1. b', '    a. c', '    b. d', '    c. ']);
});
