import { useState } from "react";
import { beforeEach, expect, it } from "vitest";
import { cleanup, fireEvent, render, screen, waitFor } from "@testing-library/react";
import { MemoryRouter, Route, Routes, useNavigate } from "react-router-dom";
import PageHeader from "@/shared/components/PageHeader";
import { TabProvider, useTabs } from "../TabContext";
import { unsavedMessage, useReportUnsavedBill, useReportUnsavedForm } from "../posFocus";

const QUESTION = "Leave without saving?";

function Form() {
  const navigate = useNavigate();
  const [values, setValues] = useState({ name: "", number: "" });
  const markUnchanged = useReportUnsavedForm("this supplier", values);
  return (
    <>
      <PageHeader title="Form page" onBack={() => navigate("/masters")} />
      <input aria-label="Name" value={values.name} onChange={(event) => setValues({ ...values, name: event.target.value })} />
      <input aria-label="Search" />
      <button onClick={() => setValues((old) => ({ ...old, number: "7" }))}>Number arrives</button>
      <button onClick={markUnchanged}>Saved</button>
    </>
  );
}

function Bill() {
  useReportUnsavedBill([{}, {}]);
  return <p>Bill page</p>;
}

function Shell() {
  const { tabs, activeTabId, addTab, closeTab, switchTab, navigateActiveTab } = useTabs();
  return (
    <>
      <p>{`${tabs.length} tabs`}</p>
      <button onClick={addTab}>New tab</button>
      <button onClick={() => closeTab(activeTabId)}>Close tab</button>
      <button onClick={() => switchTab("dashboard")}>First tab</button>
      <button onClick={() => navigateActiveTab("/masters")}>Menu</button>
      <button onClick={() => navigateActiveTab("/form")}>Menu, same page</button>
      <Routes>
        <Route path="/form" element={<Form key={activeTabId} />} />
        <Route path="/bill" element={<Bill />} />
        <Route path="*" element={<p>Other page</p>} />
      </Routes>
    </>
  );
}

const open = (path = "/form") => {
  render(<MemoryRouter initialEntries={[path]}><TabProvider><Shell /></TabProvider></MemoryRouter>);
};
const type = () => fireEvent.change(screen.getByLabelText("Name"), { target: { value: "Surat Mill" } });
const press = (name) => fireEvent.click(screen.getByRole("button", { name, hidden: true }));

beforeEach(() => {
  cleanup();
  localStorage.clear();
});

it.each(["New tab", "Menu", "Back"])("%s asks first when something was typed, and Stay keeps it", async (name) => {
  open();
  type();
  press(name);
  expect(screen.getByText(QUESTION)).toBeInTheDocument();
  expect(screen.getByText(/What you entered for this supplier is not saved/)).toBeInTheDocument();
  press("Stay");
  await waitFor(() => expect(screen.queryByText(QUESTION)).not.toBeInTheDocument());
  expect(screen.getByLabelText("Name")).toHaveValue("Surat Mill");
  press(name);
  press("Leave and discard");
  if (name === "New tab") expect(screen.getByLabelText("Name")).toHaveValue("");
  else expect(screen.getByText("Other page")).toBeInTheDocument();
  expect(unsavedMessage()).toBe("");
});

it("closing or switching the open tab asks first", async () => {
  open();
  press("New tab");
  type();
  press("Close tab");
  expect(screen.getByText(QUESTION)).toBeInTheDocument();
  press("Stay");
  expect(screen.getByText("2 tabs")).toBeInTheDocument();
  await waitFor(() => expect(screen.queryByText(QUESTION)).not.toBeInTheDocument());
  press("First tab");
  expect(screen.getByText(QUESTION)).toBeInTheDocument();
});

it("a form that was only opened, or only filled in by the page, never asks", () => {
  open();
  press("Number arrives");
  fireEvent.change(screen.getByLabelText("Search"), { target: { value: "abc" } });
  expect(unsavedMessage()).toBe("");
  press("Menu");
  expect(screen.queryByText(QUESTION)).not.toBeInTheDocument();
  expect(screen.getByText("Other page")).toBeInTheDocument();
});

it("does not ask after saving, and asks again after the next change", () => {
  open();
  type();
  press("Saved");
  press("Number arrives");
  expect(unsavedMessage()).toBe("");
  fireEvent.change(screen.getByLabelText("Name"), { target: { value: "Surat Mills" } });
  expect(unsavedMessage()).not.toBe("");
  press("Menu, same page");
  expect(screen.queryByText(QUESTION)).not.toBeInTheDocument();
});

it("an open bill asks from the menu, and names how many items", () => {
  open("/bill");
  press("Menu");
  expect(screen.getByText(/This bill has 2 items that are not saved/)).toBeInTheDocument();
  press("Leave and discard");
  expect(screen.getByText("Other page")).toBeInTheDocument();
});

it("closing or reloading the browser tab warns only when something would be lost", () => {
  open();
  const leave = () => {
    const event = new Event("beforeunload", { cancelable: true });
    window.dispatchEvent(event);
    return event.defaultPrevented;
  };
  expect(leave()).toBe(false);
  type();
  expect(leave()).toBe(true);
});
