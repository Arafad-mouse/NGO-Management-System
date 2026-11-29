import { CreateOrganization, useAuth, useOrganization } from "@clerk/react";
import { useState } from "react";
import { useNavigate } from "react-router-dom";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { api } from "@/lib/api";

export const OrganizationCreatePage: React.FC = () => (
  <main className="flex min-h-screen items-center justify-center bg-slate-50 p-5 dark:bg-slate-950">
    <section className="w-full max-w-xl rounded-2xl border border-slate-200 bg-white p-6 shadow-sm dark:border-slate-800 dark:bg-slate-900 sm:p-9">
      <p className="text-xs font-semibold uppercase tracking-[0.18em] text-brand-700 dark:text-brand-300">Easy MFI workspace</p>
      <h1 className="mt-3 text-2xl font-semibold text-slate-900 dark:text-white">Create your institution</h1>
      <p className="mb-6 mt-2 text-sm text-slate-600 dark:text-slate-300">Your organization will own its workspace and data.</p>
      <CreateOrganization afterCreateOrganizationUrl="/onboarding/setup" />
    </section>
  </main>
);

export const OrganizationSetupPage: React.FC = () => {
  const { isLoaded, isSignedIn, orgRole } = useAuth();
  const { organization } = useOrganization();
  const navigate = useNavigate();
  const [country, setCountry] = useState("");
  const [currency, setCurrency] = useState("");
  const [isSaving, setIsSaving] = useState(false);
  const [error, setError] = useState("");

  if (!isLoaded || !isSignedIn || !organization) {
    return <main className="p-8 text-center text-sm text-slate-600">Loading organization…</main>;
  }

  const save = async (event: React.FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    setIsSaving(true);
    setError("");
    try {
      await api.organizations.synchronize(organization.name);
      const result = await api.organizations.update({
        name: organization.name,
        country: country || null,
        primary_currency: currency || null,
      });
      if (!result.success) {
        throw new Error(result.message || "Could not save organization settings.");
      }
      navigate("/", { replace: true });
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : "Could not save organization settings.");
    } finally {
      setIsSaving(false);
    }
  };

  if (orgRole !== "org:admin") {
    return <main className="p-8 text-center text-sm text-rose-700">Organization admin access is required to complete setup.</main>;
  }

  return (
    <main className="flex min-h-screen items-center justify-center bg-slate-50 p-5 dark:bg-slate-950">
      <form onSubmit={save} className="w-full max-w-xl space-y-5 rounded-2xl border border-slate-200 bg-white p-6 shadow-sm dark:border-slate-800 dark:bg-slate-900 sm:p-9">
        <div>
          <p className="text-xs font-semibold uppercase tracking-[0.18em] text-brand-700 dark:text-brand-300">Workspace setup</p>
          <h1 className="mt-3 text-2xl font-semibold text-slate-900 dark:text-white">{organization.name}</h1>
          <p className="mt-2 text-sm text-slate-600 dark:text-slate-300">Set the institution's operating country and base currency. You can update these later.</p>
        </div>
        <label className="block space-y-2 text-sm font-medium text-slate-700 dark:text-slate-200">
          Country code
          <Input autoComplete="country" maxLength={2} value={country} onChange={(event) => setCountry(event.target.value.toUpperCase())} placeholder="e.g. SO" />
        </label>
        <label className="block space-y-2 text-sm font-medium text-slate-700 dark:text-slate-200">
          Base currency
          <Input maxLength={3} value={currency} onChange={(event) => setCurrency(event.target.value.toUpperCase())} placeholder="e.g. SOS" />
        </label>
        {error && <p role="alert" className="text-sm text-rose-700">{error}</p>}
        <Button type="submit" isLoading={isSaving} className="w-full">Save and open workspace</Button>
      </form>
    </main>
  );
};
