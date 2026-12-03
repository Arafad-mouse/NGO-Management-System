import React from "react";
import { useParams, useNavigate } from "react-router-dom";
import { EmptyState } from "@/components/ui/empty-state";

export const ModulePlaceholderPage: React.FC = () => {
  const { module } = useParams<{ module: string }>();
  const navigate = useNavigate();
  const title = (module || "Module")
    .split("-")
    .map((w) => w.charAt(0).toUpperCase() + w.slice(1))
    .join(" ");

  return (
    <div className="flex h-full items-center justify-center p-6">
      <EmptyState
        variant="general"
        title={title}
        description={`The ${title} module is part of the Easy MFI roadmap and is under development. Financing products, guarantors, collateral, treasury and ledger features will be enabled here.`}
        actionText="Back to Dashboard"
        onAction={() => navigate("/admin/dashboard")}
      />
    </div>
  );
};

export default ModulePlaceholderPage;
