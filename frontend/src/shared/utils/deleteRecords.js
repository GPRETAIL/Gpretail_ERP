import { toast } from "react-toastify";
import api from "@/shared/api/apiClient";

const AT_ONCE = 5; // Each delete looks through every kind of document, so a long selection goes in small groups.

/** The question before a delete. The server keeps a used record and switches it off (SafeDelete). */
export const deleteQuestion = (name) =>
  `Delete "${name}"? If bills, stock or other records use it, it is switched off instead and those records stay. Otherwise it is removed for good.`;

export const deleteManyQuestion = (count) =>
  `Delete ${count} selected records? Those used in bills, stock or other records are switched off instead, and those records stay. The others are removed for good.`;

const reasonOf = (error) => error?.response?.data?.message || "Check the connection and try again.";

/**
 * Deletes records and tells the user what really happened to each: deleted, switched off, or refused.
 * @param {{ url: string, config?: object }[]} targets
 * @param {(handled: object[]) => void} [onHandled] gets the targets that were deleted or switched off
 * @returns {Promise<number>} how many the server handled (deleted or switched off)
 */
export async function deleteRecords(targets, onHandled) {
  const answers = [];
  for (let start = 0; start < targets.length; start += AT_ONCE) {
    answers.push(...await Promise.allSettled(targets.slice(start, start + AT_ONCE).map(({ url, config }) => (config ? api.delete(url, config) : api.delete(url)))));
  }
  const done = answers.filter((answer) => answer.status === "fulfilled").map((answer) => answer.value?.data || {});
  const failed = answers.filter((answer) => answer.status === "rejected");
  const switchedOff = done.filter((data) => data.data?.switched_off);

  onHandled?.(targets.filter((_, index) => answers[index].status === "fulfilled"));

  if (targets.length === 1) {
    if (failed.length) toast.error(`Not deleted. ${reasonOf(failed[0].reason)}`);
    else if (switchedOff.length) toast.info(done[0].message, { autoClose: 8000 });
    else toast.success(done[0].message || "Deleted.");
    return done.length;
  }
  if (done.length > switchedOff.length) toast.success(`${done.length - switchedOff.length} deleted.`);
  if (switchedOff.length) toast.info(`${switchedOff.length} switched off instead of deleted, so the records that use them stay complete.`, { autoClose: 8000 });
  if (failed.length) toast.error(`${failed.length} not deleted. ${reasonOf(failed[0].reason)}`);
  return done.length;
}
