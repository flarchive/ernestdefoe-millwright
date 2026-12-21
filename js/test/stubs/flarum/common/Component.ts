// Core's Component as far as the tests need it: attrs come from the vnode.
export default class Component<Attrs = any> {
  attrs!: Attrs;
  oninit(vnode: any) {
    this.attrs = vnode.attrs;
  }
  onbeforeupdate(vnode: any) {
    this.attrs = vnode.attrs;
  }
  oncreate(_vnode?: any) {}
  onupdate(_vnode?: any) {}
  onremove(_vnode?: any) {}
}

export type ComponentAttrs = Record<string, unknown>;
