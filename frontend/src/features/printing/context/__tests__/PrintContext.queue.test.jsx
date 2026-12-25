import { act, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { expect, it, vi } from "vitest";
import { PrintProvider, usePrintContext } from "@/features/printing/context/PrintContext";
const mocks = vi.hoisted(() => ({ print: vi.fn() }));
vi.mock("react-redux", () => ({ useSelector: () => ({ id: 1, name: "Cashier" }) }));
vi.mock("@/features/printing/utils/localPrinterService", () => ({
  connectLocalPrinterService: vi.fn(async () => ({ name: "Printer" })), detectLocalPrinterService: vi.fn(async () => true), disconnectLocalPrinterService: vi.fn(), getServicePrinters: vi.fn(async () => ({})), isLocalPrinterServiceConnected: vi.fn(() => false), printWithLocalService: mocks.print,
}));
const Controls = () => {
  const { printHtml, connected } = usePrintContext();
  return <><button disabled={!connected} onClick={() => printHtml("first", { label: "First" })}>First</button><button onClick={() => printHtml("second", { label: "Second" })}>Second</button></>;
};
it("automatically prints a second invoice queued while the first is still processing", async () => {
  let finishFirst;
  mocks.print.mockImplementationOnce(() => new Promise(done => { finishFirst = done; })).mockResolvedValue(undefined);
  render(<PrintProvider><Controls /></PrintProvider>);
  await waitFor(() => expect(screen.getByRole("button", { name: "First" })).toBeEnabled());
  fireEvent.click(screen.getByRole("button", { name: "First" }));
  await waitFor(() => expect(mocks.print).toHaveBeenCalledTimes(1));
  fireEvent.click(screen.getByRole("button", { name: "Second" }));
  expect(mocks.print).toHaveBeenCalledTimes(1);
  await act(async () => finishFirst());
  await waitFor(() => expect(mocks.print).toHaveBeenCalledTimes(2));
  expect(mocks.print.mock.calls.map(([job]) => job.html)).toEqual(["first", "second"]);
});

const Queue = () => {
  const { printHtml, connected, jobs, retryJob, clearFinished } = usePrintContext();
  return <>
    <button disabled={!connected} onClick={() => ["fails", "prints"].forEach(html => printHtml(html, { label: html }))}>Print both</button>
    <ul>{jobs.map(job => <li key={job.id}>{job.html} {job.status}<button onClick={() => retryJob(job.id)}>Retry</button></li>)}</ul>
    <button onClick={clearFinished}>Clear</button>
  </>;
};
it("keeps a failed print in the list until it is retried or cleared", async () => {
  vi.useFakeTimers({ shouldAdvanceTime: true });
  vi.spyOn(window, "confirm").mockReturnValue(true);
  try {
    mocks.print.mockReset().mockImplementation(async ({ html }) => { if (html === "fails") throw new Error("Paper out"); });
    render(<PrintProvider><Queue /></PrintProvider>);
    await waitFor(() => expect(screen.getByRole("button", { name: "Print both" })).toBeEnabled());
    fireEvent.click(screen.getByRole("button", { name: "Print both" }));
    await waitFor(() => expect(screen.getAllByRole("listitem").map(row => row.textContent)).toEqual(["fails failedRetry", "prints doneRetry"]));
    await act(async () => { await vi.advanceTimersByTimeAsync(11000); });
    expect(screen.getAllByRole("listitem").map(row => row.textContent)).toEqual(["fails failedRetry"]);
    fireEvent.click(screen.getByRole("button", { name: "Retry" }));
    await waitFor(() => expect(mocks.print).toHaveBeenCalledTimes(3));
    await waitFor(() => expect(screen.getAllByRole("listitem")).toHaveLength(1)); // the retry takes the old row's place
    await waitFor(() => expect(screen.getByRole("listitem")).toHaveTextContent("fails failed"));
    fireEvent.click(screen.getByRole("button", { name: "Clear" }));
    expect(screen.queryByRole("listitem")).toBeNull();
  } finally {
    vi.useRealTimers();
    vi.restoreAllMocks();
  }
});
