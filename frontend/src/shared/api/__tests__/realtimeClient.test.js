import { beforeEach, expect, it, vi } from "vitest";
import { listen, notificationChannels, personalChannel } from "@/shared/api/realtimeClient";
import api from "@/shared/api/apiClient";

const pusher = vi.hoisted(() => ({ options: null, subscribe: vi.fn(), unsubscribe: vi.fn(), disconnect: vi.fn(), channel: { bind: vi.fn(), unbind: vi.fn() } }));
vi.mock("pusher-js", () => ({ default: class {
  constructor(key, options) { pusher.options = options; return pusher; }
} }));
vi.mock("@/shared/api/apiClient", () => ({ default: { post: vi.fn() } }));

beforeEach(() => {
  vi.clearAllMocks();
  pusher.subscribe.mockReturnValue(pusher.channel);
  localStorage.setItem("user", JSON.stringify({ id: 9, store_id: 2, store_ids: [2, 5], realtime: { key: "server-key", cluster: "ap2" } }));
});

it("signs private channels through the API with the signed-in user's session", async () => {
  const stop = listen("private-store-2", "approvals.updated", vi.fn());
  api.post.mockResolvedValue({ data: { auth: "key:signature" } });
  const callback = vi.fn();
  pusher.options.channelAuthorization.customHandler({ socketId: "1.2", channelName: "private-store-2" }, callback);
  await vi.waitFor(() => expect(callback).toHaveBeenCalledWith(null, { auth: "key:signature" }));
  expect(api.post).toHaveBeenCalledWith("/realtime/auth", { socket_id: "1.2", channel_name: "private-store-2" });
  stop();
});

it("signs channels joined together in one request, and one at a time on a server that cannot", async () => {
  const stop = listen("private-store-2", "approvals.updated", vi.fn());
  const sign = pusher.options.channelAuthorization.customHandler;
  const own = vi.fn(), company = vi.fn();
  const join = () => { sign({ socketId: "1.2", channelName: "private-user-9" }, own); sign({ socketId: "1.2", channelName: "private-company" }, company); };

  api.post.mockResolvedValueOnce({ data: { channels: { "private-user-9": { auth: "key:own" }, "private-company": null } } });
  join();
  await vi.waitFor(() => expect(company).toHaveBeenCalledWith(expect.any(Error), null));
  expect(own).toHaveBeenCalledWith(null, { auth: "key:own" });
  expect(api.post).toHaveBeenCalledExactlyOnceWith("/realtime/auth", { socket_id: "1.2", channel_names: ["private-user-9", "private-company"] });

  api.post.mockReset().mockRejectedValueOnce({ response: { status: 422 } }).mockResolvedValue({ data: { auth: "key:single" } });
  join();
  await vi.waitFor(() => expect(company).toHaveBeenCalledWith(null, { auth: "key:single" }));
  expect(api.post).toHaveBeenCalledTimes(3);
  stop();
});

it("shares one channel between listeners and closes the connection with the last one", () => {
  const first = listen("private-user-9", "approval.decided", vi.fn());
  const second = listen("private-user-9", "notifications.updated", vi.fn());
  expect(pusher.subscribe).toHaveBeenCalledTimes(1);
  first();
  first(); // stopping twice is harmless
  expect(pusher.unsubscribe).not.toHaveBeenCalled();
  second();
  expect(pusher.unsubscribe).toHaveBeenCalledExactlyOnceWith("private-user-9");
  expect(pusher.disconnect).toHaveBeenCalledTimes(1);
});

it("derives the user's channels and listens to nothing before login", () => {
  expect(personalChannel()).toBe("private-user-9");
  expect(notificationChannels()).toEqual(["private-user-9", "private-company", "private-store-2", "private-store-5"]);
  localStorage.removeItem("user");
  expect(notificationChannels()).toEqual([]);
  expect(listen("", "x", vi.fn())).toBeNull();
});
