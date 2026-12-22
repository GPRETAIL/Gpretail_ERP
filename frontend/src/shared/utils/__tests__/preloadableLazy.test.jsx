import { Suspense, useState } from "react";
import { act, fireEvent, render, screen } from "@testing-library/react";
import { expect, it, vi } from "vitest";
import preloadableLazy from "@/shared/utils/preloadableLazy";

const Counter = ({ label }) => {
  const [count, setCount] = useState(0);
  return <button onClick={() => setCount(count + 1)}>{label} {count}</button>;
};

it("shows a preloaded page at once, without the placeholder", async () => {
  const load = vi.fn().mockResolvedValue({ default: Counter });
  const Page = preloadableLazy(load);
  await Page.preload();
  render(<Suspense fallback="loading"><Page label="Clicks" /></Suspense>);
  expect(screen.getByRole("button")).toHaveTextContent("Clicks 0");
  expect(load).toHaveBeenCalledTimes(1);
});

it("keeps the page's state on a later render when it was not preloaded", async () => {
  const Page = preloadableLazy(async () => ({ default: Counter }));
  const view = render(<Suspense fallback="loading"><Page label="A" /></Suspense>);
  await act(async () => {});
  fireEvent.click(await screen.findByRole("button"));
  view.rerender(<Suspense fallback="loading"><Page label="B" /></Suspense>);
  expect(screen.getByRole("button")).toHaveTextContent("B 1");
});

it("tries again after a file failed to load", async () => {
  const load = vi.fn().mockRejectedValueOnce(new Error("offline")).mockResolvedValue({ default: Counter });
  const Page = preloadableLazy(load);
  await expect(Page.preload()).rejects.toThrow("offline");
  render(<Suspense fallback="loading"><Page label="Clicks" /></Suspense>);
  expect(await screen.findByRole("button")).toHaveTextContent("Clicks 0");
});
