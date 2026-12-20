/** The message to show for a failed save: the server's own message, else the first field error, else the fallback. */
export const apiError = (error, fallback) => {
  const data = error?.response?.data;
  const first = data?.errors && Object.values(data.errors).flat()[0];
  return (data?.message && data.message !== "Validation failed" && data.message !== "Validation error" ? data.message : first) || data?.message || fallback;
};
