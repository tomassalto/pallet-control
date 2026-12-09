import { useMemo } from "react";
import { useQuery, useMutation, useQueryClient } from "@tanstack/react-query";
import { apiGet, apiPost, apiDelete, apiPatch } from "../api/client";

export function useOrderDetail(orderId) {
  const queryClient = useQueryClient();

  const orderQuery = useQuery({
    queryKey: ["order", orderId],
    queryFn: async () => {
      const data = await apiGet(`/orders/${orderId}`);
      return data;
    },
    enabled: !!orderId,
    staleTime: 30000,
  });

  const canFinalizeQuery = useQuery({
    queryKey: ["order", "can-finalize", orderId],
    queryFn: async () => {
      const data = await apiGet(`/orders/${orderId}/can-finalize`);
      return data;
    },
    enabled: !!orderId && orderQuery.data?.order?.status === "open",
  });

  const attachPalletMutation = useMutation({
    mutationFn: (palletId) =>
      apiPost(`/orders/${orderId}/attach-pallet`, { pallet_id: palletId }),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ["order", orderId] });
    },
  });

  const detachPalletMutation = useMutation({
    mutationFn: (palletId) =>
      apiDelete(`/orders/${orderId}/detach-pallet/${palletId}`),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ["order", orderId] });
    },
  });

  const finalizeMutation = useMutation({
    mutationFn: () => apiPost(`/orders/${orderId}/finalize`),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ["order", orderId] });
      queryClient.invalidateQueries({ queryKey: ["orders"] });
    },
  });

  const updateStatusMutation = useMutation({
    mutationFn: (status) =>
      apiPatch(`/orders/${orderId}`, { status }),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ["order", orderId] });
    },
  });

  const reopenMutation = useMutation({
    mutationFn: () => apiPost(`/orders/${orderId}/reopen`),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ["order", orderId] });
      queryClient.invalidateQueries({ queryKey: ["orders"] });
    },
  });

  return {
    order: orderQuery.data?.order,
    pallets: orderQuery.data?.pallets || [],
    items: orderQuery.data?.items || [],
    tickets: orderQuery.data?.order?.tickets || [],
    highlightsReady: orderQuery.data?.highlights_ready ?? false,
    pendingItemsCount: orderQuery.data?.pending_items_count ?? 0,
    pendingItemIds: orderQuery.data?.pending_item_ids ?? [],
    isLoading: orderQuery.isLoading,
    error: orderQuery.error,
    canFinalize: canFinalizeQuery.data?.can_finalize ?? false,
    canFinalizeLoading: canFinalizeQuery.isLoading,
    refetch: orderQuery.refetch,
    attachPallet: attachPalletMutation.mutate,
    attachPalletLoading: attachPalletMutation.isPending,
    detachPallet: detachPalletMutation.mutate,
    detachPalletLoading: detachPalletMutation.isPending,
    finalizeAsync: finalizeMutation.mutateAsync,
    finalizing: finalizeMutation.isPending,
    updateStatus: updateStatusMutation.mutate,
    reopenAsync: reopenMutation.mutateAsync,
    reopening: reopenMutation.isPending,
  };
}

export function useAvailablePallets({ enabled = true, excludedIds = [] } = {}) {
  const normalizedExcludedIds = useMemo(
    () => [...new Set(excludedIds.map(Number).filter(Boolean))].sort((a, b) => a - b),
    [excludedIds],
  );

  return useQuery({
    queryKey: ["pallets", "available", normalizedExcludedIds],
    queryFn: async () => {
      const data = await apiGet(`/pallets?limit=200`);
      const allPallets = Array.isArray(data) ? data : data.data || [];
      if (normalizedExcludedIds.length === 0) {
        return allPallets;
      }

      const excludedSet = new Set(normalizedExcludedIds);
      return allPallets.filter((pallet) => !excludedSet.has(Number(pallet.id)));
    },
    enabled,
    staleTime: 60000,
  });
}
