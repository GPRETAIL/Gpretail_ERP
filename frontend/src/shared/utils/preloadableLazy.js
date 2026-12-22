import { createElement, lazy, useState } from "react";

/**
 * React.lazy with a preload(). Once its file has loaded, the page renders at once instead of showing a placeholder
 * first: React keeps any placeholder up for at least 300 ms, even when the file arrives sooner.
 */
export default function preloadableLazy(load) {
  let Loaded = null;
  let pending = null;
  const preload = () => {
    pending ??= load().then(module => {
      Loaded = module.default;
      return module;
    }).catch(error => {
      pending = null; // The next render or preload tries again.
      throw error;
    });
    return pending;
  };
  const Lazy = lazy(preload);
  const Preloadable = props => {
    // Chosen once per mount: swapping the component later would reset the page's state.
    const [Page] = useState(() => Loaded || Lazy);
    return createElement(Page, props);
  };
  Preloadable.preload = preload;
  return Preloadable;
}
