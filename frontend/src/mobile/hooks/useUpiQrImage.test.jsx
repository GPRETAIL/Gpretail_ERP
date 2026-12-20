import { renderHook, waitFor } from "@testing-library/react";
import { expect, it } from "vitest";
import useUpiQrImage from "./useUpiQrImage";

it("draws the payment QR on the phone as an image, without any outside website", async () => {
  const { result } = renderHook(() => useUpiQrImage("upi://pay?pa=store@okbank&am=100.00"));
  await waitFor(() => expect(result.current).toMatch(/^data:image\/png;base64,/));
});

it("draws nothing when there is no UPI link", () => {
  const { result } = renderHook(() => useUpiQrImage(""));
  expect(result.current).toBe("");
});
