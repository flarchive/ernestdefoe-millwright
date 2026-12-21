import m from 'mithril';

// Core's Button, marked so a test can tell it from a bare <button>; it wraps its label like core's does.
export default {
  view(vnode: any) {
    const { className, ...attrs } = vnode.attrs;
    return m('button', { type: 'button', className, 'data-core-button': '', ...attrs }, m('span.Button-label', vnode.children));
  },
};
