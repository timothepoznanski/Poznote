'use strict';

// A note title or a file name written between quotes in an attribute must not
// be able to close it: on the attachments page a title such as
// T" onfocus="..." became an attribute of the link, and ran.

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const JS = path.join(__dirname, '../../src/public/js');

// What an element does with its text: & < > are escaped, quotes are not
const document = {
    createElement: () => {
        let text = '';
        return {
            set textContent(value) { text = String(value); },
            get innerHTML() { return text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;'); },
        };
    },
    createTextNode: value => value,
};

// Every "escapeHtml"-like function of the scripts, by file
function escapers(source) {
    const found = [];
    for (const start of source.matchAll(/function\s+(\w*[eE]scape\w*)\s*\(\w+\)\s*\{/g)) {
        const end = source.slice(start.index).search(/\n\s*\}\n/);
        const code = source.slice(start.index, start.index + end + source.slice(start.index + end).indexOf('}') + 1);
        if (/innerHTML/.test(code)) found.push({ name: start[1], code });
    }
    return found;
}

const files = fs.readdirSync(JS).filter(name => name.endsWith('.js') && !name.endsWith('.min.js'));
const usedInAttribute = name => new RegExp('=\\\\?["\'](?:\\$\\{|\'\\s*\\+\\s*|"\\s*\\+\\s*)[^"\'<>]*?\\b' + name + '\\(');

test('the attachments page escapes the quotes of a title', () => {
    const source = fs.readFileSync(path.join(JS, 'attachments-list.js'), 'utf8');
    const [escaper] = escapers(source);
    const escaped = vm.runInNewContext(`(${escaper.code})(value)`, { document, value: `T" onfocus="x" <b>'` });
    assert.equal(escaped, 'T&quot; onfocus=&quot;x&quot; &lt;b&gt;&#039;');
    assert.doesNotMatch(source, /data-attachment-id="\$\{att\.id\}"/);
});

test('the shared escaper, which other scripts borrow, escapes quotes', () => {
    const [escaper] = escapers(fs.readFileSync(path.join(JS, 'globals.js'), 'utf8'));
    assert.equal(vm.runInNewContext(`(${escaper.code})('a"b\\'c')`, { document }), 'a&quot;b&#039;c');
});

test('no script writes in an attribute what an escaper leaving quotes returned', () => {
    let checked = 0;
    for (const file of files) {
        const source = fs.readFileSync(path.join(JS, file), 'utf8');
        const own = escapers(source);
        // A file without an escaper of its own uses the one of globals.js
        const candidates = own.length || !/\bescapeHtml\(/.test(source) || /function\s+escapeHtml\b|escapeHtml\s*[=:]/.test(source)
            ? own
            : escapers(fs.readFileSync(path.join(JS, 'globals.js'), 'utf8'));
        for (const { name, code } of candidates) {
            if (!usedInAttribute(name).test(source)) continue;
            checked++;
            assert.doesNotMatch(vm.runInNewContext(`(${code})('"')`, { document }), /"/, `${file}: ${name}() is used in an attribute and leaves quotes as they are`);
        }
    }
    assert.ok(checked > 1, 'the check finds the escapers it is about');
});
