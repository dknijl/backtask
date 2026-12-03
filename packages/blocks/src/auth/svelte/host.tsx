/**
 * Copyright (c) 2023-present Plane Software, Inc. and contributors
 * SPDX-License-Identifier: AGPL-3.0-only
 * See the LICENSE file for details.
 */

import { useEffect, useRef, useState } from "react";
import { mount, unmount, type Component } from "svelte";
import { writable, type Readable } from "svelte/store";

export function SvelteFormHost<P extends object>({
  component,
  options,
}: {
  component: Component<{ options: Readable<P> }>;
  options: P;
}) {
  const target = useRef<HTMLDivElement>(null);
  const [props] = useState(() => writable(options));
  useEffect(() => {
    props.set(options);
  }, [props, options]);
  useEffect(() => {
    if (!target.current) return;
    const form = mount(component, { target: target.current, props: { options: props } });
    return () => {
      void unmount(form);
    };
  }, [component, props]);
  return <div ref={target} />;
}
