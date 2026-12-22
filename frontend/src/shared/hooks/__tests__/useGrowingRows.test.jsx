import { act, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import useGrowingRows from "@/shared/hooks/useGrowingRows";

let reveal;
beforeEach(() => {
  vi.stubGlobal("IntersectionObserver", class {
    constructor(callback) { reveal = () => callback([{ isIntersecting: true }]); }
    observe() {}
    disconnect() {}
  });
});
afterEach(() => vi.unstubAllGlobals());

function List({ rows }) {
  const { shown, markerRef } = useGrowingRows(rows);
  return <ul>{shown.map((row) => <li key={row}>{row}</li>)}{markerRef ? <li ref={markerRef}>more</li> : null}</ul>;
}
const rows = (count) => Array.from({ length: count }, (_, index) => `Row ${index + 1}`);
const drawn = () => screen.queryAllByText(/^Row /).length;

it("draws the first rows, then more as the marker comes into view, to the last one", () => {
  render(<List rows={rows(400)} />);
  expect(drawn()).toBe(150);
  act(() => reveal());
  expect(drawn()).toBe(300);
  act(() => reveal());
  expect(drawn()).toBe(400);
  expect(screen.queryByText("more")).toBeNull();
});

it("draws every row for printing", () => {
  render(<List rows={rows(400)} />);
  act(() => { window.dispatchEvent(new Event("beforeprint")); });
  expect(drawn()).toBe(400);
});

it("draws a short list whole", () => {
  render(<List rows={rows(20)} />);
  expect(drawn()).toBe(20);
  expect(screen.queryByText("more")).toBeNull();
});
