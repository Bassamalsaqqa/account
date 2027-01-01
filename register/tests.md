# Host tests · الاختبارات المحلية

[Matrix · السجل](matrix.md) · [Inputs · المصدر](inputs.csv) · [Full index · التفاصيل](tests.csv) · [Run conditions · التنفيذ](method.md)

Each method opens its source at the tested commit or in the isolated test harness. An individual test pass covers its assertions. It grants no device or release approval.

كل رابط يفتح مصدر الاختبار في الإصدار المحدد أو ضمن ملفات الاختبار الإضافية. نجاح الاختبار يخص شروطه فقط ولا يعتمد الجهاز أو الإصدار.

## AppLaunchTargetResolverTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [testBlankOriginRefusesDemoInDebugWithoutOptIn](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/navigation/AppLaunchTargetResolverTest.kt#L86) | PASS |
| focused | [testBlankOriginRefusesDemoInRelease](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/navigation/AppLaunchTargetResolverTest.kt#L70) | PASS |
| focused | [testDebugExplicitDemoAllowed](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/navigation/AppLaunchTargetResolverTest.kt#L28) | PASS |
| focused | [testExistingStaffReadWorkspacePilotConfigBackcompatWithBlankOriginRefusesDemo](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/navigation/AppLaunchTargetResolverTest.kt#L200) | PASS |
| focused | [testExistingStaffReadWorkspacePilotConfigBackcompatWithValidOrigin](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/navigation/AppLaunchTargetResolverTest.kt#L188) | PASS |
| focused | [testFullShellFalsePreservesStaffWorkspace](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/navigation/AppLaunchTargetResolverTest.kt#L175) | PASS |
| focused | [testFullShellWithInvalidOrBlankOriginRoutesToUnconfigured](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/navigation/AppLaunchTargetResolverTest.kt#L152) | PASS |
| focused | [testFullShellWithValidOriginRoutesToFullShell](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/navigation/AppLaunchTargetResolverTest.kt#L139) | PASS |
| focused | [testHttpLoopbackAllowedInDebugOnlyWhenExplicitlyFlagged](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/navigation/AppLaunchTargetResolverTest.kt#L222) | PASS |
| focused | [testIsValidOriginDirectContract](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/navigation/AppLaunchTargetResolverTest.kt#L323) | PASS |
| focused | [testMalformedAndInsecureOriginsRefused](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/navigation/AppLaunchTargetResolverTest.kt#L297) | PASS |
| focused | [testNonDebugPolicyDemoRefusedEvenWithOptIn](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/navigation/AppLaunchTargetResolverTest.kt#L57) | PASS |
| focused | [testNonLoopbackHttpRefusedInAllVariants](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/navigation/AppLaunchTargetResolverTest.kt#L275) | PASS |
| focused | [testReleaseDemoRefusedEvenWithOptIn](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/navigation/AppLaunchTargetResolverTest.kt#L40) | PASS |
| focused | [testValidOriginRoutesToStaffWorkspaceInDebug](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/navigation/AppLaunchTargetResolverTest.kt#L114) | PASS |
| focused | [testValidOriginRoutesToStaffWorkspaceInRelease](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/navigation/AppLaunchTargetResolverTest.kt#L102) | PASS |
| focused | [testValidOriginTakesPrecedenceOverDemoOptInInDebug](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/navigation/AppLaunchTargetResolverTest.kt#L126) | PASS |

## AuthenticationFailureTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [transportCategoriesAreAllowlistedAndMessagesNeverEchoUntrustedData](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/AuthenticationFailureTest.kt#L11) | PASS |

## BalanceAndCurrencyPresentationRegressionTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [collectionPickerCannotUseACachedPhoneWhileWaitingOrAfterASearchFailure](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/BalanceAndCurrencyPresentationRegressionTest.kt#L178) | PASS |
| focused | [customerDetailScreen_liveStatement2dpAndHistoricalCurrencyRows_never3dpOrTenantFallback](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/BalanceAndCurrencyPresentationRegressionTest.kt#L668) | PASS |
| focused | [customerDetailScreen_nullBalanceCreditLimitNoNaN_subCentAndHistoricalCurrencyIsolated](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/BalanceAndCurrencyPresentationRegressionTest.kt#L588) | PASS |
| focused | [customerStatement_preservesHistoricalUsdCurrencyThroughRepositoryAdapterAndViewModel](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/BalanceAndCurrencyPresentationRegressionTest.kt#L1513) | PASS |
| focused | [fullDebtShortcut_unrepresentableSubCentDebt_disabledWithExplanation_andBlocks3dpEntry](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/BalanceAndCurrencyPresentationRegressionTest.kt#L962) | PASS |
| focused | [historicalCustomerStatementRow_preservesTransactionCurrency_andRejects0005PaidTolerance](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/BalanceAndCurrencyPresentationRegressionTest.kt#L771) | PASS |
| focused | [supplierDetailReflectsTheSamePayableAfterAdvancesAsTheDirectory](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/BalanceAndCurrencyPresentationRegressionTest.kt#L912) | PASS |
| focused | [supplierDetailScreen_arRtlNegativeSubCentAdvance_displaysLessThanOneCentJod](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/BalanceAndCurrencyPresentationRegressionTest.kt#L927) | PASS |
| focused | [viewModelPaymentFeedbackAndStatementText_preserveJodSubCentAndHistoricalCurrency](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/BalanceAndCurrencyPresentationRegressionTest.kt#L1343) | PASS |

## BillDetailUiTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [changingReceiptSessionArabicCompact](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/screens/BillDetailUiTest.kt#L319) | PASS |
| focused | [changingReceiptSessionArabicLarge](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/screens/BillDetailUiTest.kt#L316) | PASS |
| focused | [changingReceiptSessionDropsOldProductAndFailsClosed](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/screens/BillDetailUiTest.kt#L322) | PASS |
| focused | [changingReceiptSessionEnglishLarge](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/screens/BillDetailUiTest.kt#L315) | PASS |
| focused | [clearedReturnArabic](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/screens/BillDetailUiTest.kt#L452) | PASS |
| focused | [clearedReturnEnglish](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/screens/BillDetailUiTest.kt#L451) | PASS |
| focused | [completedBillCanReviewOriginalOutsideLoadedProductPage](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/screens/BillDetailUiTest.kt#L228) | PASS |
| focused | [completedHistoryCannotStartAnotherReceipt](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/screens/BillDetailUiTest.kt#L266) | PASS |
| focused | [completedWithoutOriginalCannotSend](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/screens/BillDetailUiTest.kt#L251) | PASS |
| focused | [draftIsHistoryOnlyAndDoesNotCountAsPaid](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/screens/BillDetailUiTest.kt#L507) | PASS |
| focused | [failedSupplierHistoryAllowsArabicRetryOnlyWithAccess](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/screens/BillDetailUiTest.kt#L167) | PASS |
| focused | [freshOutsideCatalogPurchasesEnglish](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/screens/BillDetailUiTest.kt#L350) | PASS |
| focused | [freshOutsideCatalogPurchasesEnglishLarge](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/screens/BillDetailUiTest.kt#L312) | PASS |
| focused | [freshOutsideCatalogSupplierArabic](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/screens/BillDetailUiTest.kt#L352) | PASS |
| focused | [freshOutsideCatalogSupplierArabicLarge](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/screens/BillDetailUiTest.kt#L313) | PASS |
| focused | [futureBillWithoutPaymentsDoesNotClaimSettlement](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/screens/BillDetailUiTest.kt#L474) | PASS |
| focused | [incompleteHistoryKeepsRowsAndWithholdsTotalsUntilComplete](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/screens/BillDetailUiTest.kt#L143) | PASS |
| focused | [listedReceiptArabic](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/screens/BillDetailUiTest.kt#L292) | PASS |
| focused | [listedReceiptEnglish](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/screens/BillDetailUiTest.kt#L291) | PASS |
| focused | [mixedBillLoadsOnClickRetriesAndLocksOriginalLine](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/screens/BillDetailUiTest.kt#L189) | PASS |
| focused | [postedSupplierCostsAndAuthoritativeTotalsSurviveReopeningUntilAccessEnds](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/screens/BillDetailUiTest.kt#L39) | PASS |
| focused | [purchaseWriterGetsConfirmationWithoutAccessToVendorStatements](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/screens/BillDetailUiTest.kt#L124) | PASS |
| focused | [receiverSeesOnlyTheReceiptForThatBillInBothLanguages](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/screens/BillDetailUiTest.kt#L106) | PASS |
| focused | [replacedReaderDiscardsLateResponse](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/screens/BillDetailUiTest.kt#L491) | PASS |
| focused | [restartPartialOutsideCatalogPurchases](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/screens/BillDetailUiTest.kt#L287) | PASS |
| focused | [restartPartialOutsideCatalogSupplier](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/screens/BillDetailUiTest.kt#L289) | PASS |
| focused | [staleStatusOffersCloseWithoutRetry](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/screens/BillDetailUiTest.kt#L531) | PASS |
| focused | [supplierAccountIsNeverInferredFromOneBillOrShownWithoutAccess](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/screens/BillDetailUiTest.kt#L426) | PASS |
| focused | [supplierManagerCanSeeSavesWithoutPaymentAccessInBothLanguages](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/screens/BillDetailUiTest.kt#L89) | PASS |
| focused | [supplierVoidHasNoOpenAction](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/screens/BillDetailUiTest.kt#L521) | PASS |

## CatalogBasketAmountRegressionTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [addPriceFollowsTheSameProductAsTheCatalogActionWhenSearchResultsOverlap](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/CatalogBasketAmountRegressionTest.kt#L60) | PASS |
| focused | [fractionalQuantityRemainsSelectedAndShowsItsTaxedLineAmountInArabic](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/CatalogBasketAmountRegressionTest.kt#L99) | PASS |
| focused | [legacyDemoLineWithoutCurrencyScaleShowsExactPrice](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/CatalogBasketAmountRegressionTest.kt#L137) | PASS |
| focused | [missingUnitIdsCannotTurnDifferentLineUnitsIntoOneCatalogQuantity](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/CatalogBasketAmountRegressionTest.kt#L75) | PASS |
| focused | [mixedUnitAndCustomPriceLinesShowTheirActualCombinedAmount](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/CatalogBasketAmountRegressionTest.kt#L44) | PASS |
| focused | [pairedJodArabic](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/CatalogBasketAmountRegressionTest.kt#L158) | PASS |
| focused | [pairedJodEnglish](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/CatalogBasketAmountRegressionTest.kt#L155) | PASS |
| focused | [sameUnitWithDifferentPricesRequiresChoosingALineInTheBasket](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/CatalogBasketAmountRegressionTest.kt#L89) | PASS |
| focused | [storedLineTotalIsPreservedByThePreview](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/CatalogBasketAmountRegressionTest.kt#L109) | PASS |
| focused | [storedTotalRemainsVisibleEvenWhenCurrentTaxIsUnavailable](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/CatalogBasketAmountRegressionTest.kt#L145) | PASS |
| focused | [unresolvedTaxAndMissingPriceDoNotPresentConfirmedAmounts](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/CatalogBasketAmountRegressionTest.kt#L119) | PASS |
| focused | [unresolvedTaxWithCurrencyScaleDoesNotPresentConfirmedAmount](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/CatalogBasketAmountRegressionTest.kt#L129) | PASS |

## CatalogSaleJourneyTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [fractionArabic](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/CatalogSaleJourneyTest.kt#L144) | PASS |
| focused | [fractionEnglish](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/CatalogSaleJourneyTest.kt#L142) | PASS |
| focused | [lateSearchArabic](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/CatalogSaleJourneyTest.kt#L218) | PASS |
| focused | [lateSearchEnglish](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/CatalogSaleJourneyTest.kt#L217) | PASS |
| focused | [partialCapacityArabic](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/CatalogSaleJourneyTest.kt#L146) | PASS |
| focused | [partialCapacityEnglish](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/CatalogSaleJourneyTest.kt#L145) | PASS |
| focused | [repeatArabic](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/CatalogSaleJourneyTest.kt#L92) | PASS |
| focused | [repeatEnglish](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/CatalogSaleJourneyTest.kt#L91) | PASS |

## DodyUiReviewRegressionTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [allocationCurrencyLabel_customerAndSupplierDialogs_useTargetDocumentCurrency](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/DodyUiReviewRegressionTest.kt#L381) | PASS |
| focused | [invoiceReviewScreen_usesExactBusinessCurrencyBidiIsolates_andUnavailableWhenTaxUnresolved](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/DodyUiReviewRegressionTest.kt#L233) | PASS |

## DraftRevalidationRegressionTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [newSaleScreen_repeatedProductLines_composeDrawerDoesNotCrashAndTargetsByLineId](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/DraftRevalidationRegressionTest.kt#L993) | PASS |

## EverydayUsabilityFixesRegressionTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [testCustomersScreenAndDetail_hideCollectButtonsWithoutReceiptPermission](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/EverydayUsabilityFixesRegressionTest.kt#L1113) | PASS |
| focused | [testProductionCategoryFilters_hideCategoriesWithNoMappedProducts_andRevealMatchingCategory](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/EverydayUsabilityFixesRegressionTest.kt#L514) | PASS |
| focused | [testQuickCollectAndPay_policyGating_hidesUnauthorizedButtonsAndBlocksVmActions](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/EverydayUsabilityFixesRegressionTest.kt#L1060) | PASS |
| focused | [testQuickCollectPartyPicker_reachesCustomer35BeyondFirst30_disambiguatesAndPreservesDetailPostCollect](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/EverydayUsabilityFixesRegressionTest.kt#L1161) | PASS |
| focused | [testQuickPayPartyPicker_reachesSupplier35BeyondFirst30_disambiguatesCodeAndPhone](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/EverydayUsabilityFixesRegressionTest.kt#L1272) | PASS |

## ExampleUnitTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [advancesAndDebts_areSeparatedWithoutConflation](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ExampleUnitTest.kt#L375) | PASS |
| focused | [aggregateStock_multipleLinesOfSameProduct_rejectsWhenCombinedDemandExceedsStock](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ExampleUnitTest.kt#L554) | PASS |
| focused | [customerAndSupplierEditing_andPhysicalGoodsReceiptGrn_preserveFinancialAndStockSeparation](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ExampleUnitTest.kt#L1786) | PASS |
| focused | [invoiceHistoryAndReceipts_longReceiptCreditDistinctionAndSimulatedPrinter_behaveTruthfully](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ExampleUnitTest.kt#L1379) | PASS |
| focused | [physicalGoodsReceiptGrn_rejectsUnknownBill_unrelatedProduct_mismatchedQuantity_textOnlyBill_andDuplicateReceipt](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ExampleUnitTest.kt#L1903) | PASS |
| focused | [salesDraftsAndQuotations_saveResumeDeleteAndFormat_neverMutateInventoryOrDrawerCash](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ExampleUnitTest.kt#L1710) | PASS |
| focused | [sampleCatalogFinancialConsistency_invoicesLineItemsReceiptsCustomerBalancesAndStatements_reconcile100Percent](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ExampleUnitTest.kt#L2026) | PASS |
| focused | [samplePurchaseLinesMatchBillsReceiptsAndSupplierPayables](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ExampleUnitTest.kt#L2008) | PASS |

## ExpandedNativeTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| supplement | [account](harness/ExpandedNativeTest.kt#L99) | PASS |
| supplement | [adjustStock](harness/ExpandedNativeTest.kt#L471) | PASS |
| supplement | [allBalances](harness/ExpandedNativeTest.kt#L699) | PASS |
| supplement | [allocate](harness/ExpandedNativeTest.kt#L704) | PASS |
| supplement | [bill](harness/ExpandedNativeTest.kt#L196) | PASS |
| supplement | [billVoid](harness/ExpandedNativeTest.kt#L201) | PASS |
| supplement | [catalogError](harness/ExpandedNativeTest.kt#L267) | PASS |
| supplement | [catalogInvalid](harness/ExpandedNativeTest.kt#L268) | PASS |
| supplement | [catalogRetry](harness/ExpandedNativeTest.kt#L269) | PASS |
| supplement | [collect](harness/ExpandedNativeTest.kt#L123) | PASS |
| supplement | [company](harness/ExpandedNativeTest.kt#L233) | PASS |
| supplement | [continuation](harness/ExpandedNativeTest.kt#L271) | PASS |
| supplement | [createCatalog](harness/ExpandedNativeTest.kt#L378) | PASS |
| supplement | [customer](harness/ExpandedNativeTest.kt#L113) | PASS |
| supplement | [customerPayment](harness/ExpandedNativeTest.kt#L207) | PASS |
| supplement | [customers](harness/ExpandedNativeTest.kt#L301) | PASS |
| supplement | [demoSelector](harness/ExpandedNativeTest.kt#L364) | PASS |
| supplement | [denied](harness/ExpandedNativeTest.kt#L114) | PASS |
| supplement | [discount](harness/ExpandedNativeTest.kt#L491) | PASS |
| supplement | [drafts](harness/ExpandedNativeTest.kt#L504) | PASS |
| supplement | [editCustomer](harness/ExpandedNativeTest.kt#L425) | PASS |
| supplement | [editPrice](harness/ExpandedNativeTest.kt#L466) | PASS |
| supplement | [emptyActions](harness/ExpandedNativeTest.kt#L736) | PASS |
| supplement | [emptyReview](harness/ExpandedNativeTest.kt#L522) | PASS |
| supplement | [expense](harness/ExpandedNativeTest.kt#L103) | PASS |
| supplement | [expenseRecovery](harness/ExpandedNativeTest.kt#L244) | PASS |
| supplement | [goods](harness/ExpandedNativeTest.kt#L184) | PASS |
| supplement | [invalidAccount](harness/ExpandedNativeTest.kt#L727) | PASS |
| supplement | [invoiceDenied](harness/ExpandedNativeTest.kt#L270) | PASS |
| supplement | [invoices](harness/ExpandedNativeTest.kt#L309) | PASS |
| supplement | [limitedBalances](harness/ExpandedNativeTest.kt#L701) | PASS |
| supplement | [liveEdit](harness/ExpandedNativeTest.kt#L565) | PASS |
| supplement | [liveMovement](harness/ExpandedNativeTest.kt#L567) | PASS |
| supplement | [loadFailed](harness/ExpandedNativeTest.kt#L227) | PASS |
| supplement | [locked](harness/ExpandedNativeTest.kt#L222) | PASS |
| supplement | [mfa](harness/ExpandedNativeTest.kt#L229) | PASS |
| supplement | [movement](harness/ExpandedNativeTest.kt#L566) | PASS |
| supplement | [noBalances](harness/ExpandedNativeTest.kt#L702) | PASS |
| supplement | [noProducts](harness/ExpandedNativeTest.kt#L476) | PASS |
| supplement | [offline](harness/ExpandedNativeTest.kt#L224) | PASS |
| supplement | [partial](harness/ExpandedNativeTest.kt#L627) | PASS |
| supplement | [pay](harness/ExpandedNativeTest.kt#L125) | PASS |
| supplement | [pendingEdit](harness/ExpandedNativeTest.kt#L563) | PASS |
| supplement | [pendingRows](harness/ExpandedNativeTest.kt#L247) | PASS |
| supplement | [picker](harness/ExpandedNativeTest.kt#L117) | PASS |
| supplement | [printer](harness/ExpandedNativeTest.kt#L101) | PASS |
| supplement | [product](harness/ExpandedNativeTest.kt#L204) | PASS |
| supplement | [purchase](harness/ExpandedNativeTest.kt#L183) | PASS |
| supplement | [purchaseDenied](harness/ExpandedNativeTest.kt#L190) | PASS |
| supplement | [purchaseHistory](harness/ExpandedNativeTest.kt#L259) | PASS |
| supplement | [purchaseRecovered](harness/ExpandedNativeTest.kt#L193) | PASS |
| supplement | [purchaseReturn](harness/ExpandedNativeTest.kt#L189) | PASS |
| supplement | [quantity](harness/ExpandedNativeTest.kt#L482) | PASS |
| supplement | [quick](harness/ExpandedNativeTest.kt#L120) | PASS |
| supplement | [quickItem](harness/ExpandedNativeTest.kt#L102) | PASS |
| supplement | [quote](harness/ExpandedNativeTest.kt#L497) | PASS |
| supplement | [recovery](harness/ExpandedNativeTest.kt#L226) | PASS |
| supplement | [recoveryCode](harness/ExpandedNativeTest.kt#L230) | PASS |
| supplement | [reports](harness/ExpandedNativeTest.kt#L568) | PASS |
| supplement | [reportsDenied](harness/ExpandedNativeTest.kt#L758) | PASS |
| supplement | [reset](harness/ExpandedNativeTest.kt#L334) | PASS |
| supplement | [restricted](harness/ExpandedNativeTest.kt#L234) | PASS |
| supplement | [retryReceipt](harness/ExpandedNativeTest.kt#L452) | PASS |
| supplement | [saleLocked](harness/ExpandedNativeTest.kt#L216) | PASS |
| supplement | [salePending](harness/ExpandedNativeTest.kt#L219) | PASS |
| supplement | [salesReturn](harness/ExpandedNativeTest.kt#L435) | PASS |
| supplement | [scanner](harness/ExpandedNativeTest.kt#L100) | PASS |
| supplement | [shift](harness/ExpandedNativeTest.kt#L112) | PASS |
| supplement | [signIn](harness/ExpandedNativeTest.kt#L228) | PASS |
| supplement | [signOut](harness/ExpandedNativeTest.kt#L325) | PASS |
| supplement | [staffCustomers](harness/ExpandedNativeTest.kt#L363) | PASS |
| supplement | [staffProducts](harness/ExpandedNativeTest.kt#L362) | PASS |
| supplement | [statement](harness/ExpandedNativeTest.kt#L430) | PASS |
| supplement | [stockTransfer](harness/ExpandedNativeTest.kt#L460) | PASS |
| supplement | [storage](harness/ExpandedNativeTest.kt#L223) | PASS |
| supplement | [supplier](harness/ExpandedNativeTest.kt#L182) | PASS |
| supplement | [supplierPayment](harness/ExpandedNativeTest.kt#L213) | PASS |
| supplement | [supplierReadOnly](harness/ExpandedNativeTest.kt#L745) | PASS |
| supplement | [suppliers](harness/ExpandedNativeTest.kt#L305) | PASS |
| supplement | [taxOptions](harness/ExpandedNativeTest.kt#L599) | PASS |
| supplement | [unavailableCustomer](harness/ExpandedNativeTest.kt#L523) | PASS |
| supplement | [unconfigured](harness/ExpandedNativeTest.kt#L225) | PASS |
| supplement | [unsupportedDiscount](harness/ExpandedNativeTest.kt#L526) | PASS |
| supplement | [webEdit](harness/ExpandedNativeTest.kt#L564) | PASS |

## InkJadeCheckoutVisualTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| render | [ar320Dark](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeCheckoutVisualTest.kt#L265) | PASS |
| render | [ar360Dark](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeCheckoutVisualTest.kt#L274) | PASS |
| render | [ar360Light](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeCheckoutVisualTest.kt#L271) | PASS |
| render | [ar800Dark](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeCheckoutVisualTest.kt#L280) | PASS |
| render | [ar800Light](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeCheckoutVisualTest.kt#L277) | PASS |
| render | [demoReferencesKeepTheirPrefixWithoutExpandingLiveIdentifiers](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeCheckoutVisualTest.kt#L294) | PASS |
| render | [en320Light](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeCheckoutVisualTest.kt#L268) | PASS |
| render | [en360Dark](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeCheckoutVisualTest.kt#L286) | PASS |
| render | [en360Light](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeCheckoutVisualTest.kt#L283) | PASS |
| render | [en800Dark](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeCheckoutVisualTest.kt#L292) | PASS |
| render | [en800Light](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeCheckoutVisualTest.kt#L289) | PASS |
| render | [shortDialogActionsAreReachableAtDoubleScale](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeCheckoutVisualTest.kt#L306) | PASS |

## InkJadeCorrectionTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| render | [demoStatementExplainsEqualChargesAndPaymentsWithoutChangingTheRecordedBalance](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeCorrectionTest.kt#L414) | PASS |
| render | [everyAvailableInvoiceFilterIsWholeAndSelectableWithoutHorizontalScrollingAtDoubleText](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeCorrectionTest.kt#L235) | PASS |
| render | [heldDraftKeepsTheDateBeforeTheTimeInEitherDirection](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeCorrectionTest.kt#L430) | PASS |
| render | [invalidBillNeverProjectsCreditAndCorrectionRestoresExactRemainders](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeCorrectionTest.kt#L94) | PASS |
| render | [narrowChoicePairsRemainFullyReachableAtDoubleText](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeCorrectionTest.kt#L319) | PASS |
| render | [numberedUnitsKeepExactQuantitiesIncludingWholeValuesBeyondLongRange](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeCorrectionTest.kt#L451) | PASS |
| render | [previewIsolatesPhonesDatesReferencesAndSignedMoneyWithoutAlteringTheReviewedText](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeCorrectionTest.kt#L474) | PASS |
| render | [productEditorShowsTheFullExpiryDateAndLabelAtDoubleText](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeCorrectionTest.kt#L384) | PASS |
| render | [purchaseReturnExplainsTheSupplierCreditAndStockEffectInBothLanguages](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeCorrectionTest.kt#L401) | PASS |
| render | [receiptDefaultsFollowLanguageUntilEditedAndNumberedUnitsStayDistinct](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeCorrectionTest.kt#L456) | PASS |
| render | [scannerAvailabilityHasRoomBesideALongPackNameInBothLanguages](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeCorrectionTest.kt#L495) | PASS |
| render | [selectionIsVisibleInBothThemesWithoutMovingOrReplacingCustomIcons](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeCorrectionTest.kt#L273) | PASS |
| render | [stockPresetsTranslateWhileTypedTextAndQuantitySurviveDirectionAndLanguageChanges](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeCorrectionTest.kt#L164) | PASS |
| render | [stockPreviewShowsOnlyRecordedPricesAndExplainsItsLimit](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeCorrectionTest.kt#L358) | PASS |
| render | [supplierExcessBlocksBothProjectionsButAllowsARealAdvance](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeCorrectionTest.kt#L130) | PASS |

## InkJadeFieldTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| render | [numericEditorIncludesBothSlotsAndHasNoEdgeOrIndicator](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeFieldTest.kt#L39) | PASS |
| render | [wholeFieldIncludesBothSlotsAndHasNoEdgeOrIndicator](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeFieldTest.kt#L37) | PASS |

## InkJadeJourneyTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| render | [accountActionsKeepWholeWordsAndTouchTargetsAtDoubleText](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeJourneyTest.kt#L1016) | PASS |
| render | [bothCompactArabicActionsCanBeSeenAndTappedAtDoubleText](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeJourneyTest.kt#L1444) | PASS |
| render | [chooseTheRightAccountAfterScrollingSimilarNamesAtDoubleText](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeJourneyTest.kt#L173) | PASS |
| render | [customerHistoryCountRequiresAConfirmedStatementAfterRetry](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeJourneyTest.kt#L1077) | PASS |
| render | [demoExpenseSelectionWrapsAndChangesAtDoubleText](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeJourneyTest.kt#L1255) | PASS |
| render | [demoRowsShareSaleTimesWithoutMovingTodaysSalesIntoTheFuture](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeJourneyTest.kt#L237) | PASS |
| render | [emptyBasketShowsTheUnitPriceAndStockUsedByTapAndScan](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeJourneyTest.kt#L527) | PASS |
| render | [homeDistinguishesMissingRecentInvoicesFromAConfirmedEmptyList](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeJourneyTest.kt#L103) | PASS |
| render | [latinSearchAndBothDirectoriesAtDoubleText](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeJourneyTest.kt#L637) | PASS |
| render | [latinSellingUnitInArabicKeepsItsQuantityAndPrice](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeJourneyTest.kt#L831) | PASS |
| render | [liveCashCountArabic](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeJourneyTest.kt#L1351) | PASS |
| render | [liveCashCountEnglish](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeJourneyTest.kt#L1350) | PASS |
| render | [liveExpenseArabic](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeJourneyTest.kt#L1283) | PASS |
| render | [liveExpenseEnglish](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeJourneyTest.kt#L1282) | PASS |
| render | [missingServerUsesDeviceLocaleAndThemedLayoutWithoutAWorkspace](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeJourneyTest.kt#L437) | PASS |
| render | [openSupplierBillsUsePayableColorForBothMetricAndRow](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeJourneyTest.kt#L1226) | PASS |
| render | [partialFilterTotalsFitAfterScrollingAtDoubleText](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeJourneyTest.kt#L764) | PASS |
| render | [paymentPortionKeepsDocumentCurrencyAndValueAtDoubleText](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeJourneyTest.kt#L382) | PASS |
| render | [peopleAndCatalogArabic](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeJourneyTest.kt#L379) | PASS |
| render | [peopleAndCatalogEnglish](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeJourneyTest.kt#L378) | PASS |
| render | [productIdentityPriceAndMixedUnitEditorAtDoubleText](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeJourneyTest.kt#L858) | PASS |
| render | [purchaseSearchAndSupplierIdentityWrapAtDoubleText](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeJourneyTest.kt#L957) | PASS |
| render | [sellingUnitsAtDoubleText](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeJourneyTest.kt#L911) | PASS |
| render | [sellingUnitsFollowThePrintedPriceInBothLanguages](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeJourneyTest.kt#L799) | PASS |
| render | [statementInvoiceAndTimestampKeepTheirOrder](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeJourneyTest.kt#L935) | PASS |
| render | [supplierPaymentsShowOnlyWorkspaceConfirmationsWithBalanceAccess](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeJourneyTest.kt#L1160) | PASS |
| render | [tabletCatalogAndLineControlsShareOneBasket](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeJourneyTest.kt#L464) | PASS |
| render | [trackedStockInPhoneBasket](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeJourneyTest.kt#L459) | PASS |
| render | [trackedStockInTabletBasket](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeJourneyTest.kt#L461) | PASS |
| render | [twoBottlesPaidThroughReceiptHomeAndHistoryArabic](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeJourneyTest.kt#L101) | PASS |
| render | [twoBottlesPaidThroughReceiptHomeAndHistoryEnglish](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InkJadeJourneyTest.kt#L100) | PASS |

## InvoiceDraftPresentationTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [pendingStatementCheckDisablesBothActionsAndCannotExportAfterDismissalOrReplacement](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoiceDraftPresentationTest.kt#L1873) | PASS |
| focused | [receiptExportBlocksLostGrantOnCopy](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoiceDraftPresentationTest.kt#L986) | PASS |
| focused | [receiptExportBlocksLostGrantOnShare](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoiceDraftPresentationTest.kt#L987) | PASS |
| focused | [receiptExportBlocksUnseenRevocationOnCopy](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoiceDraftPresentationTest.kt#L984) | PASS |
| focused | [receiptExportBlocksUnseenRevocationOnShare](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoiceDraftPresentationTest.kt#L985) | PASS |
| focused | [receiptExportDoesNotOutliveItsReviewOrResumeAfterPause](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoiceDraftPresentationTest.kt#L916) | PASS |
| focused | [receiptExportKeepsSummaryBytesWhenDetailBecomesAvailable](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoiceDraftPresentationTest.kt#L992) | PASS |
| focused | [receiptExportRejectsFailedOrStaleCopy](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoiceDraftPresentationTest.kt#L989) | PASS |
| focused | [receiptExportRejectsFailedOrStaleShare](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoiceDraftPresentationTest.kt#L990) | PASS |
| focused | [receiptExportRequiresReviewAndReadGrantEvenWhenCheckoutRemainsVisible](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoiceDraftPresentationTest.kt#L871) | PASS |
| focused | [receiptShare_failureRetryAndCopyArabic](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoiceDraftPresentationTest.kt#L380) | PASS |
| focused | [receiptShare_failureRetryAndCopyEnglish](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoiceDraftPresentationTest.kt#L378) | PASS |
| focused | [statementExportRequiresAnUnchangedOnlineReadForEveryAction](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoiceDraftPresentationTest.kt#L1524) | PASS |
| focused | [statementRechecksExpiryBeforeBothActions](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoiceDraftPresentationTest.kt#L1660) | PASS |
| focused | [statement_onlySharesTheReviewedLiveText_andClosesOnLossOfScope](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoiceDraftPresentationTest.kt#L1916) | PASS |
| focused | [touchReturnKeepsQueryFilterAndOpenedRowInBothDirections](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoiceDraftPresentationTest.kt#L632) | PASS |

## InvoicePaymentJourneyTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [backArabic](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoicePaymentJourneyTest.kt#L369) | PASS |
| focused | [backEnglish](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoicePaymentJourneyTest.kt#L368) | PASS |
| focused | [cancelArabic](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoicePaymentJourneyTest.kt#L221) | PASS |
| focused | [cancelEnglish](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoicePaymentJourneyTest.kt#L220) | PASS |
| focused | [correctionArabic](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoicePaymentJourneyTest.kt#L225) | PASS |
| focused | [correctionEnglish](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoicePaymentJourneyTest.kt#L224) | PASS |
| focused | [directArabic](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoicePaymentJourneyTest.kt#L223) | PASS |
| focused | [directEnglish](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoicePaymentJourneyTest.kt#L222) | PASS |
| focused | [escapeArabic](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoicePaymentJourneyTest.kt#L367) | PASS |
| focused | [escapeEnglish](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoicePaymentJourneyTest.kt#L366) | PASS |
| focused | [historyArabic](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoicePaymentJourneyTest.kt#L144) | PASS |
| focused | [historyEnglish](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoicePaymentJourneyTest.kt#L143) | PASS |
| focused | [keyboardArabic](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoicePaymentJourneyTest.kt#L365) | PASS |
| focused | [keyboardEnglish](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoicePaymentJourneyTest.kt#L364) | PASS |
| focused | [pickerArabic](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoicePaymentJourneyTest.kt#L497) | PASS |
| focused | [pickerEnglish](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoicePaymentJourneyTest.kt#L496) | PASS |
| focused | [supplierArabic](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoicePaymentJourneyTest.kt#L455) | PASS |
| focused | [supplierEnglish](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoicePaymentJourneyTest.kt#L454) | PASS |

## InvoiceReviewDockAndFractionalStockRegressionTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [catalogDecrementRequiresOneCompatibleLineButLineEditsRemainAvailable](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoiceReviewDockAndFractionalStockRegressionTest.kt#L58) | PASS |
| focused | [dockConsequenceStrip_320dp_arAndEn_longCustomerNamesStackCleanlyWithFullStockAndAccessibleName](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoiceReviewDockAndFractionalStockRegressionTest.kt#L253) | PASS |
| focused | [dockConsequenceStrip_393dp_arAndEn_longCustomerNamesPreserveFullStockAndSeparationWithAccessibleName](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoiceReviewDockAndFractionalStockRegressionTest.kt#L192) | PASS |
| focused | [fractionalBaseUnit_075of125Kg_320dp_arAndEn_showsRemainingNotMaxAndDisablesPlusOne](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoiceReviewDockAndFractionalStockRegressionTest.kt#L338) | PASS |
| focused | [fractionalBaseUnit_075of125Kg_393dp_arAndEn_showsRemainingNotMaxAndDisablesPlusOne](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoiceReviewDockAndFractionalStockRegressionTest.kt#L312) | PASS |
| focused | [fractionalBaseUnit_075of125Kg_doesNotClaimMaxStock_preservesPlusOneVsExactEntry_andTrulyMaxedAt125](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoiceReviewDockAndFractionalStockRegressionTest.kt#L364) | PASS |
| focused | [packagedUnit_partialBaseRemainderLessThanOnePackage_claimsMaxStockAndBlocksFractionalAndOverCap](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoiceReviewDockAndFractionalStockRegressionTest.kt#L420) | PASS |
| focused | [scanDoesNotAnnounceAnUnchangedDuplicateLineQuantity](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoiceReviewDockAndFractionalStockRegressionTest.kt#L86) | PASS |

## InvoiceReviewLineLimitTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [arabic](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoiceReviewLineLimitTest.kt#L32) | PASS |
| focused | [english](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/InvoiceReviewLineLimitTest.kt#L31) | PASS |

## LivePermissionNavigationTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [customRoleUsesActualServerPermissions](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/navigation/LivePermissionNavigationTest.kt#L34) | PASS |
| focused | [customerDirectoryRequiresAnExplicitLiveGrantEvenForOwners](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/navigation/LivePermissionNavigationTest.kt#L25) | PASS |
| focused | [ownerLabelDoesNotGrantMissingPermissions](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/navigation/LivePermissionNavigationTest.kt#L9) | PASS |
| focused | [supplierPaymentNeedsBothPaymentAndCostAccess](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/navigation/LivePermissionNavigationTest.kt#L17) | PASS |

## LiveSurfacesIntegrationUiTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [aReadOnlyClerkNeverSeesCachedMoneyOrAnUnpostableCustomItem](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/LiveSurfacesIntegrationUiTest.kt#L258) | PASS |
| focused | [homeDistinguishesAnUnavailableCashBalanceFromZeroAndRespectsAccess](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/LiveSurfacesIntegrationUiTest.kt#L337) | PASS |
| focused | [homeScreen_displaysDashesForUnknownMoney_noZeroInvention](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/LiveSurfacesIntegrationUiTest.kt#L484) | PASS |
| focused | [homeScreen_usesAuthoritativeHomeValuesInLive_notLocalStats](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/LiveSurfacesIntegrationUiTest.kt#L374) | PASS |

## MerchantCheckoutTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [invoiceReviewScreen_progressiveDisclosure_expandsCustomerAndDiscountSections](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantCheckoutTest.kt#L303) | PASS |

## MerchantHomeTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [homeScreen_activeBasket_showsResumeButtonAsDominantAction_andNavigatesToReview](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantHomeTest.kt#L104) | PASS |
| focused | [homeScreen_assertsNoMisleadingReceiveStockOrDemoBanners](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantHomeTest.kt#L284) | PASS |
| focused | [homeScreen_emptyBasket_showsNewSalePrimaryAction_andNoResumeButton](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantHomeTest.kt#L57) | PASS |
| focused | [homeScreen_fractionalBasket075_showsResumeSaleWithExact075CountAndTotal](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantHomeTest.kt#L324) | PASS |
| focused | [homeScreen_roleGating_ownerVsCashier_purchaseAffordanceAndFinancialPrivacy](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantHomeTest.kt#L215) | PASS |
| focused | [homeScreen_stockSummaryRow_navigatesToCatalog_andNeverMutatesRepositoryStock](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantHomeTest.kt#L151) | PASS |

## MerchantNavigationTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [backRestoresSearchAndCategoryForEachWorkspace](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantNavigationTest.kt#L74) | PASS |
| focused | [collectStartsChooserWithoutPosting](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantNavigationTest.kt#L54) | PASS |
| focused | [historicalReceiptReturnsToSalesWithoutClearingActiveBasket](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantNavigationTest.kt#L63) | PASS |
| focused | [lowStockEntryClearsInventoryFiltersWithoutMutatingSaleOrStock](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantNavigationTest.kt#L104) | PASS |
| focused | [moneyChooserCancelRestoresExactOriginWithoutNavigation](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantNavigationTest.kt#L90) | PASS |
| focused | [newCustomerQuickActionUsesCustomerDirectory](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantNavigationTest.kt#L132) | PASS |
| focused | [openMerchantActionConsumesPreviousPendingAndRoutesProductAndSupplierFromHome](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantNavigationTest.kt#L140) | PASS |
| focused | [purchaseEntryOpensFormAndBackDismissesItFirst](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantNavigationTest.kt#L41) | PASS |
| focused | [quickAddCancelKeepsSaleAndOrigin](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantNavigationTest.kt#L10) | PASS |
| focused | [quickCollectionShowsUpdatedAccountAndKeepsSuccessFeedback](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantNavigationTest.kt#L120) | PASS |
| focused | [rootsReselectAndSaleOptionsPreserveDraft](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantNavigationTest.kt#L28) | PASS |

## MerchantPrivacyTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [customerDirectory_ownerRendersDebtAndAdvanceAggregates_downgradeToCashierRemovesBoth_whileIndividualBalancesAndActionsRemain](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantPrivacyTest.kt#L70) | PASS |
| focused | [productCatalog_launchCreateEditor_downgradeToCashierDismissesEditorAndCostInput_restoreOwnerDoesNotReopenStaleDialog](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantPrivacyTest.kt#L137) | PASS |
| focused | [productDetail_editDialog_downgradeToCashierDismissesEditorAndCostSection_restoreOwnerDoesNotReopenStaleDialog](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantPrivacyTest.kt#L211) | PASS |
| focused | [productEditor_blankCostPreventsSubmit_explicitZeroCostEnablesAndCapturesZeroCost_neverFabricatesSeventyFivePercent](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantPrivacyTest.kt#L296) | PASS |
| focused | [productEditor_explicitNonZeroCost_enablesSubmitAndCapturesExactCost](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantPrivacyTest.kt#L400) | PASS |

## MerchantPurchaseAccountingRegressionTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [billUsesOpeningSupplierEvenWhenDetailIsLeftBeforeComposition](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantPurchaseAccountingRegressionTest.kt#L354) | PASS |
| focused | [choosingASupplierOutsideTheFirstPageSurvivesClearingSearchButNotCompanyAccess](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantPurchaseAccountingRegressionTest.kt#L319) | PASS |
| focused | [clearedPurchaseEditorKeepsExactCostAndTheCurrencyRoundedLineTotal](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantPurchaseAccountingRegressionTest.kt#L669) | PASS |
| focused | [directPurchaseKeepsExplicitSearchChoiceUntilListedSupplierIsWithdrawn](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantPurchaseAccountingRegressionTest.kt#L77) | PASS |
| focused | [newBillFromAnotherSupplierDiscardsDismissedLinesAndPayment](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantPurchaseAccountingRegressionTest.kt#L366) | PASS |
| focused | [openingSupplierFromDetailDoesNotSurviveDirectoryWithdrawal](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantPurchaseAccountingRegressionTest.kt#L252) | PASS |
| focused | [purchaseRecoveryBlocksEditingAndAcknowledgementAndSessionSwitchClearSavedInputs](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantPurchaseAccountingRegressionTest.kt#L631) | PASS |
| focused | [purchaseSubmissionEndsOnCancellationAndCannotReopenAfterSessionExit](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantPurchaseAccountingRegressionTest.kt#L517) | PASS |
| focused | [regressionP0_1_fractionalCost_and_centRounding](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantPurchaseAccountingRegressionTest.kt#L919) | PASS |
| focused | [regressionP0_1_grn_receivingLineIdentity_partialReceiving_and_idempotentReplay](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantPurchaseAccountingRegressionTest.kt#L838) | PASS |
| focused | [regressionP0_1_repeatSku_differentCosts_exactPricedLines_total40_payable40_stockUnchangedUntilGrn](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantPurchaseAccountingRegressionTest.kt#L711) | PASS |
| focused | [regressionP0_2_advancePayment_and_overpayment_contract](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantPurchaseAccountingRegressionTest.kt#L1034) | PASS |
| focused | [regressionP0_2_structuredTotalReadOnly_neverFallsBackToFinancial](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantPurchaseAccountingRegressionTest.kt#L968) | PASS |
| focused | [regressionP0_3_activityScenario_activityRecreation_preservesDialogOpenFlag](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantPurchaseAccountingRegressionTest.kt#L1131) | PASS |
| focused | [regressionP0_3_stateRestorationTester_preservesWholeDraftCoherently](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantPurchaseAccountingRegressionTest.kt#L1056) | PASS |
| focused | [regressionP0_grn_negativeCases_idempotentOperationGuards_and_multilineMandatoryLineId](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantPurchaseAccountingRegressionTest.kt#L1344) | PASS |
| focused | [regressionP0_grn_purchasesPath_composeToViewModelToRepo_secondLineSelected_exactSecondReceived_confirmDisabledWhenFullyReceived](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantPurchaseAccountingRegressionTest.kt#L1160) | PASS |
| focused | [regressionP0_grn_suppliersPath_composeToViewModelToRepo_secondLineSelected_exactSecondReceived](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantPurchaseAccountingRegressionTest.kt#L1260) | PASS |
| focused | [regressionP1_explicitZeroCost_supportedMixedWithPaidGoods_blankCostRejected](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantPurchaseAccountingRegressionTest.kt#L941) | PASS |
| focused | [rejectedPurchaseKeepsEditorAcrossRestoreAndSubmitsCorrectionUnderNewKey](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantPurchaseAccountingRegressionTest.kt#L412) | PASS |
| focused | [reopenedBillKeepsOnlyTheLatestOffPageChoiceInTheSameAuthorizedScope](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantPurchaseAccountingRegressionTest.kt#L117) | PASS |
| focused | [restoredFinancialBillStaysUnsubmittedWhenOnlyItemizedPurchasesAreSupported](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantPurchaseAccountingRegressionTest.kt#L560) | PASS |
| focused | [restrictedPurchaseCannotOpenEditorOrRetryAfterRestart](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantPurchaseAccountingRegressionTest.kt#L597) | PASS |
| focused | [searchBeyondCompleteOrFailedDirectoryStaysWithinTheCurrentBillAndSession](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantPurchaseAccountingRegressionTest.kt#L212) | PASS |
| focused | [suppliersResumeDirectoryQueryOnlyAfterBillDismissalOrSelection](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantPurchaseAccountingRegressionTest.kt#L267) | PASS |

## MerchantRound3ComposeUiTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [paySupplierDialog_ui_firstFailureRetainsInputs_and_retrySucceeds](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantRound3ComposeUiTest.kt#L181) | PASS |
| focused | [physicalGoodsReceiptDialog_restoredWhileBusyHandlesRejectionLossDismissalAndSuccess](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantRound3ComposeUiTest.kt#L38) | PASS |
| focused | [physicalGoodsReceiptDialog_ui_firstFailureRetainsInputs_and_retrySucceeds](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantRound3ComposeUiTest.kt#L242) | PASS |
| focused | [physicalGoodsReceipt_purchasesRequiresReview](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantRound3ComposeUiTest.kt#L120) | PASS |
| focused | [physicalGoodsReceipt_supplierRequiresReviewInArabic](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantRound3ComposeUiTest.kt#L123) | PASS |
| focused | [receivePurchaseBillDialog_ui_multiLineAndFailureRetry](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantRound3ComposeUiTest.kt#L316) | PASS |

## MerchantRound3EngineeringTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [grnReplay_identicalOperationReturnsRecordedResult_conflictingOperationRejected](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantRound3EngineeringTest.kt#L296) | PASS |
| focused | [multiplePartialGoodsReceipts_andIdempotentRetry](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantRound3EngineeringTest.kt#L111) | PASS |
| focused | [purchasesScreen_openPayablesFilter_matchesBillsWithRemainingPayable](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantRound3EngineeringTest.kt#L188) | PASS |
| focused | [supplierPayment_overpaymentPreservesNegativeBalanceAsStoreCredit](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/MerchantRound3EngineeringTest.kt#L797) | PASS |

## NativeVisualEvidenceTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| render | [capture_01_homeScreen_ar_light_393dp](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L171) | PASS |
| render | [capture_02_populatedCatalog_ar_light_393dp](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L210) | PASS |
| render | [capture_03_cashPayment_ar_light_393dp](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L246) | PASS |
| render | [capture_03_cashPayment_en_light_393dp](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L250) | PASS |
| render | [capture_04_peopleCustomerFlow_ar_light_393dp](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L392) | PASS |
| render | [capture_05_compact360_fontScale1_5_stress](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L430) | PASS |
| render | [capture_06_en_dark_393dp](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L569) | PASS |
| render | [capture_07_compact360_fontScale2_stress](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L497) | PASS |
| render | [capture_08_appShell_ar_light_393dp](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L606) | PASS |
| render | [capture_09_fullApp_360dp_font2_stress](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L624) | PASS |
| render | [capture_10_invoicesHistory_ar_light_393dp](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L655) | PASS |
| render | [capture_11_inventoryCatalog_ar_light_393dp](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L670) | PASS |
| render | [capture_12_productDetail_ar_light_393dp](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L685) | PASS |
| render | [capture_13_peopleHubPager_ar_light_393dp](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L701) | PASS |
| render | [capture_14_settings_ar_light_393dp](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L716) | PASS |
| render | [capture_15_profile_ar_light_393dp](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L736) | PASS |
| render | [capture_16_fullApp_home_360dp_font2_stress](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L751) | PASS |
| render | [capture_17_nav_360dp_font2_ar_stress](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L935) | PASS |
| render | [capture_18_nav_393dp_font1_5_en](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L955) | PASS |
| render | [capture_19_nav_393dp_font1_ar](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L969) | PASS |
| render | [creditLabel_ar_scale1_5](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L290) | PASS |
| render | [creditLabel_ar_scale2_0](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L294) | PASS |
| render | [creditLabel_en_scale1_5](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L298) | PASS |
| render | [creditLabel_en_scale2_0](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L302) | PASS |
| render | [directoryFiltersScrollWithResultsAtDoubleText](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L1491) | PASS |
| render | [expandedHomeSeparatesCurrentBalancesFromToday](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L1163) | PASS |
| render | [landscapeShellDoubleText](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L1304) | PASS |
| render | [landscapeShellRetainsControlsWithKeyboard](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L1265) | PASS |
| render | [matrix_20_nav_360dp_full_matrix_stress](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L1090) | PASS |
| render | [matrix_21_nav_393dp_full_matrix_stress](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L1096) | PASS |
| render | [narrowShellRetainsReviewWithKeyboard](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L1250) | PASS |
| render | [navEnglishDoubleSize](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L948) | PASS |
| render | [phoneShellDoubleText](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L1301) | PASS |
| render | [shellCompact](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L1820) | PASS |
| render | [shellLandscape](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L1826) | PASS |
| render | [shellPhone](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L1823) | PASS |
| render | [shortBasketLandscape](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L1199) | PASS |
| render | [shortBasketPhone](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L1196) | PASS |
| render | [shortCatalogKeepsStockToolsAndResultsReachable](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L1673) | PASS |
| render | [statementInvoiceKeepsItsNameAndCode](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L1101) | PASS |
| render | [supplierBillCountAtDoubleSize](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L1465) | PASS |
| render | [syntheticReportsShowAuthorizedDataAndClearItOnFailureOrRestriction](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L1594) | PASS |
| render | [wideShellRetainsSearchAcrossKeyboardThreshold](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NativeVisualEvidenceTest.kt#L1247) | PASS |

## NewSaleScreenDesignTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| render | [exactSkuEnterAndImeSubmitOnceInArabic](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NewSaleScreenDesignTest.kt#L74) | PASS |
| render | [exactSkuEnterAndImeSubmitOnceInEnglish](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NewSaleScreenDesignTest.kt#L78) | PASS |
| render | [largeTypeLandscapeKeepsCatalogUsableWithFeedback](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NewSaleScreenDesignTest.kt#L292) | PASS |
| render | [largeTypeSmallPhoneKeepsCatalogUsableWithFeedback](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NewSaleScreenDesignTest.kt#L296) | PASS |
| render | [mixedUnitsGiveAnUnnamedDraftANeutralTitle](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NewSaleScreenDesignTest.kt#L61) | PASS |
| render | [newSaleScreen_compactCollapsedDock_fractionalBasketQuantity_displays075NotZero](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NewSaleScreenDesignTest.kt#L396) | PASS |
| render | [newSaleScreen_rendersNormalSearchActiveBasketFilledAndCheckoutReadyStates_inLightAndDarkThemes](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NewSaleScreenDesignTest.kt#L126) | PASS |
| render | [newSaleScreen_standardCollapsedDock_fractionalBasketQuantity_displays075NotZero](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NewSaleScreenDesignTest.kt#L402) | PASS |
| render | [newSaleScreen_wideCartHeader_fractionalBasketQuantity_displays075NotZero](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NewSaleScreenDesignTest.kt#L408) | PASS |
| render | [smallPhoneKeepsCatalogUsableWithFeedback](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/NewSaleScreenDesignTest.kt#L288) | PASS |

## OutboxClaimCasAndStaleRecoveryTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [testBatchAndLeaseDurationBoundariesAndOverflowSafety](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/mobile/outbox/OutboxClaimCasAndStaleRecoveryTest.kt#L217) | PASS |
| focused | [testClaimCasPreventsParallelDrainsAcrossConcurrentWorkers](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/mobile/outbox/OutboxClaimCasAndStaleRecoveryTest.kt#L45) | PASS |
| focused | [testLateConfirmationWithStaleClaimTokenOrExpiredLeaseIsRejected](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/mobile/outbox/OutboxClaimCasAndStaleRecoveryTest.kt#L160) | PASS |
| focused | [testStaleClaimRecoveryReclaimsAbandonedInFlightRecord](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/mobile/outbox/OutboxClaimCasAndStaleRecoveryTest.kt#L78) | PASS |
| focused | [testTimeoutTransitionsToUnknownAckWithoutConfirming](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/mobile/outbox/OutboxClaimCasAndStaleRecoveryTest.kt#L113) | PASS |

## OutboxDurabilityReopenTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [testRealDiskBackedRoomReopenPreservesQueuedRecords](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/mobile/outbox/OutboxDurabilityReopenTest.kt#L47) | PASS |
| focused | [testStartupDoesNotDeleteOrTruncateExistingQueue](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/mobile/outbox/OutboxDurabilityReopenTest.kt#L94) | PASS |

## OutboxIdempotencyAndConflictTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [testAlteredPayloadConflictRejectsReplacementAndPreservesOriginalPayload](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/mobile/outbox/OutboxIdempotencyAndConflictTest.kt#L74) | PASS |
| focused | [testDefensiveByteArrayCopyPreventsExternalMutationFromAlteringStoredPayload](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/mobile/outbox/OutboxIdempotencyAndConflictTest.kt#L155) | PASS |
| focused | [testPayloadValidationDoesNotLogSensitiveDataOnFailure](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/mobile/outbox/OutboxIdempotencyAndConflictTest.kt#L181) | PASS |
| focused | [testSameEventLostAckReplayReturnsDuplicateWithoutMutation](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/mobile/outbox/OutboxIdempotencyAndConflictTest.kt#L50) | PASS |
| focused | [testStrictUtf8RejectsMalformedBytesWithoutSilentReplacement](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/mobile/outbox/OutboxIdempotencyAndConflictTest.kt#L138) | PASS |

## OutboxTenantIsolationTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [testCrossActorIsolationPreventsUserLogoutLeakage](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/mobile/outbox/OutboxTenantIsolationTest.kt#L71) | PASS |
| focused | [testCrossTenantIsolationPreventsForeignCompanyReadsAndClaims](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/mobile/outbox/OutboxTenantIsolationTest.kt#L44) | PASS |
| focused | [testCrossTenantSameUuidCollisionSucceedsIndependentlyWithoutInterference](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/mobile/outbox/OutboxTenantIsolationTest.kt#L120) | PASS |
| focused | [testDeviceIsolationPreventsForeignDeviceClaims](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/mobile/outbox/OutboxTenantIsolationTest.kt#L102) | PASS |
| focused | [testSameTenantOtherActorOrDeviceRejectionWithZeroDataLeakage](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/mobile/outbox/OutboxTenantIsolationTest.kt#L163) | PASS |

## PartialSaleTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [arabicReview](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/PartialSaleTest.kt#L471) | PASS |
| focused | [cashierCanSaveDraftButCannotCollectOrSubmit](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/PartialSaleTest.kt#L89) | PASS |
| focused | [cashierSeesWhyReviewIsBlockedInBothLanguages](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/PartialSaleTest.kt#L282) | PASS |
| focused | [currencyScaleIsIndependentOfTheCashEntryScale](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/PartialSaleTest.kt#L323) | PASS |
| focused | [englishReview](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/PartialSaleTest.kt#L470) | PASS |
| focused | [exhaustedLeaseRemovesCashControlsAndExplainsTheLimitInBothLanguages](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/PartialSaleTest.kt#L239) | PASS |
| focused | [fractionalCashOnlySuggestsCreditWhenTheCustomerAccountIsAvailable](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/PartialSaleTest.kt#L378) | PASS |
| focused | [losingConnectionOnTenderRemovesCashControlsAndShowsBothTranslations](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/PartialSaleTest.kt#L175) | PASS |
| focused | [missingReceiptGrantAllowsOnlyExplicitUnpaidSale](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/PartialSaleTest.kt#L258) | PASS |
| focused | [noFallbackOrImplicitAccessToCustomerAccounts](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/PartialSaleTest.kt#L302) | PASS |
| focused | [noImplicitCreditOrStaleReview](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/PartialSaleTest.kt#L445) | PASS |
| focused | [offlineWalkInWithoutLeaseCannotReachOrEditTenderButCanSaveDraft](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/PartialSaleTest.kt#L114) | PASS |
| focused | [onlineOnlyFullCashStopsOnDisconnectAndKeepsTheOriginalTender](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/PartialSaleTest.kt#L139) | PASS |
| focused | [onlyConfirmedRemainderUsesCreditCapacityAndRetainsEvent](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/PartialSaleTest.kt#L426) | PASS |
| focused | [oversizeBasketCannotBeCollectedOrPostedOnAccount](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/PartialSaleTest.kt#L412) | PASS |
| focused | [singleOversizedLineStaysExactAndEditableUntilTheQuantityIsReduced](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/PartialSaleTest.kt#L357) | PASS |
| focused | [taxMismatchRemovesOpenTenderInBothLanguagesWithoutChangingTheTotal](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/PartialSaleTest.kt#L215) | PASS |

## PaymentOperationDurabilityAndRecoveryTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [ambiguousPriorPayment_neverReleasesKeyAfterUnrelated404AndForbiddenRetry](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/PaymentOperationDurabilityAndRecoveryTest.kt#L2428) | PASS |
| focused | [composeDialogs_paySupplierRecoveryAndSupplierEditorSubmitGuard](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/PaymentOperationDurabilityAndRecoveryTest.kt#L2029) | PASS |
| focused | [composeDialogs_recoveryLocksFieldsKeepRetryEnabled_blocksOtherParty_andGuardsDoubleSubmit](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/PaymentOperationDurabilityAndRecoveryTest.kt#L1974) | PASS |
| focused | [customerPayment_lostAck_dismissReopen_processRecreate_lookupErrorNoPost_lookupFoundConvergesOnce](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/PaymentOperationDurabilityAndRecoveryTest.kt#L433) | PASS |
| focused | [expenseReviewDisplaysTheExactDinarAmountBeforeResend](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/PaymentOperationDurabilityAndRecoveryTest.kt#L230) | PASS |
| focused | [fullVerticalStack_productionCustomerDialog_dismissReopenAndRecover_convergesOnce](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/PaymentOperationDurabilityAndRecoveryTest.kt#L2154) | PASS |
| focused | [initialExpenseConfirmationShowsTheSameExactDinarsItSubmits](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/PaymentOperationDurabilityAndRecoveryTest.kt#L203) | PASS |
| focused | [pendingPaymentCanRetryExactLegacyValuesWithoutConvertingThemIntoNewCashInput](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/PaymentOperationDurabilityAndRecoveryTest.kt#L1947) | PASS |
| focused | [pendingWindowRestart_customerAndSupplierUi_restoreOriginalPayload_blockOtherParty_andSubmitOnePost](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/PaymentOperationDurabilityAndRecoveryTest.kt#L2527) | PASS |
| focused | [quickPayStaleTapCannotOpenADeniedSupplier](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/PaymentOperationDurabilityAndRecoveryTest.kt#L1801) | PASS |
| focused | [quickPayStaleTapCannotRestoreARedactedPayable](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/PaymentOperationDurabilityAndRecoveryTest.kt#L1797) | PASS |
| focused | [quickPayStaleTapUsesTheRefreshedPayableWhenDetailFails](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/PaymentOperationDurabilityAndRecoveryTest.kt#L1793) | PASS |
| focused | [quickPayUsesTheSelectedSearchResultWhileTheDirectoryStillHasAnOlderAmount](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/PaymentOperationDurabilityAndRecoveryTest.kt#L1789) | PASS |
| focused | [rejectedCollectionKeepsTheEnteredAmountBillAndNoteOnTheNewKey](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/PaymentOperationDurabilityAndRecoveryTest.kt#L1025) | PASS |
| focused | [rejectedSupplierPaymentKeepsTheEnteredAmountBillAndNoteOnTheNewKey](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/PaymentOperationDurabilityAndRecoveryTest.kt#L1028) | PASS |
| focused | [supplierCreditIsIncludedInTheResultOfAnAdditionalPayment](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/PaymentOperationDurabilityAndRecoveryTest.kt#L1927) | PASS |
| focused | [supplierPayment_lostAck_dismissReopen_processRecreate_notFoundRetriesSameKey_convergesOnce](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/PaymentOperationDurabilityAndRecoveryTest.kt#L627) | PASS |
| focused | [untouchedFullBalanceFollowsRefreshButManualAmountDoesNot](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/PaymentOperationDurabilityAndRecoveryTest.kt#L1766) | PASS |
| focused | [verifiedCollectionCannotReappearAsANewEditablePayment](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/PaymentOperationDurabilityAndRecoveryTest.kt#L1287) | PASS |
| focused | [verifiedSupplierPaymentCannotReappearAsANewEditablePayment](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/PaymentOperationDurabilityAndRecoveryTest.kt#L1290) | PASS |

## PeopleHubPagerTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [cashierSession_neverComposesSuppliers_hidesSegmentedControl](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/PeopleHubPagerTest.kt#L257) | PASS |
| focused | [ownerSession_displaysSegmentedControl_withProperTabSemantics](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/PeopleHubPagerTest.kt#L85) | PASS |
| focused | [queryAndChildState_isRetainedAcrossTabSwitches](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/PeopleHubPagerTest.kt#L351) | PASS |
| focused | [roleDowngrade_resetsSupplierPageToCustomersImmediately](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/PeopleHubPagerTest.kt#L296) | PASS |
| focused | [rtlLayout_supportsArabicMirroringAndSelection](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/PeopleHubPagerTest.kt#L218) | PASS |
| focused | [supplierOnlyStaffNeverSeeCustomersAndNoGrantProducesARestrictedState](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/PeopleHubPagerTest.kt#L63) | PASS |
| focused | [swipeGesture_synchronizesPagerAndTabs](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/PeopleHubPagerTest.kt#L168) | PASS |
| focused | [tabClick_synchronizesSelectionAndContent](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/PeopleHubPagerTest.kt#L125) | PASS |

## Phase2FollowOnUiRegressionTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [cashPaymentShortfall_vmAndScreen_useStitchBidi2dpWithLtrIsolation](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/Phase2FollowOnUiRegressionTest.kt#L189) | PASS |
| focused | [customerPicker_zeroCreditLimit_consistentlyShowsExceedsLimitBadge](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/Phase2FollowOnUiRegressionTest.kt#L432) | PASS |
| focused | [customerSettlementTargets_useTargetCurrency_andShowInline2dpHintOnUnrepresentableAllocation](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/Phase2FollowOnUiRegressionTest.kt#L320) | PASS |
| focused | [editCustomerDialog_usesActiveBusinessCurrency_insteadOfHardcodedShekel](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/Phase2FollowOnUiRegressionTest.kt#L482) | PASS |
| focused | [invalidTenderKeepsInputAndHidesCalculatedAmountsArabic](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/Phase2FollowOnUiRegressionTest.kt#L136) | PASS |
| focused | [invalidTenderKeepsInputAndHidesCalculatedAmountsEnglish](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/Phase2FollowOnUiRegressionTest.kt#L132) | PASS |
| focused | [invoiceReviewScreen_usesStitchBidi2dpWithoutRawGreaterThan2dp](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/Phase2FollowOnUiRegressionTest.kt#L268) | PASS |
| focused | [supplierSettlementTargets_useTargetCurrency_andShowInline2dpHintOnUnrepresentableAllocation](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/Phase2FollowOnUiRegressionTest.kt#L375) | PASS |
| focused | [vmAndCashPaymentScreen_subCentCreditExcessAndUnrepresentable_useStitchBidi2dpWithoutRaw3dp](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/Phase2FollowOnUiRegressionTest.kt#L59) | PASS |

## ProductPickerWorkflowRegressionTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [posSale_completeWorkflow_arabicEnglishSearchCandidateAddStepperDraftResumeAndCashierPrivacy](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ProductPickerWorkflowRegressionTest.kt#L174) | PASS |
| focused | [purchasePicker_completeWorkflow_searchSelectUnitAddDuplicateProductZeroCostRemoveAndSubmit](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ProductPickerWorkflowRegressionTest.kt#L53) | PASS |

## ProductionOfflineSaleTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [productionRestrictedEntryDefaultsOffWithoutOpeningNativeStorage](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/ProductionOfflineSaleTest.kt#L1113) | PASS |
| focused | [test1_airplaneEquivalentNetworkOffCapture](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/ProductionOfflineSaleTest.kt#L93) | PASS |
| focused | [test3_restoreAndProcessKillSurvival](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/ProductionOfflineSaleTest.kt#L231) | PASS |
| focused | [test4_statusLostAckRecovery](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/ProductionOfflineSaleTest.kt#L336) | PASS |
| focused | [test5_leaseExpiryFailClosedClockUncertainty](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/ProductionOfflineSaleTest.kt#L430) | PASS |
| focused | [test9_tenantSwitchIsolation](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/ProductionOfflineSaleTest.kt#L724) | PASS |

## QuotationCopyTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [arabicDemoKeepsTheReviewedNonPostingCopy](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/QuotationCopyTest.kt#L649) | PASS |
| focused | [arabicLiveQuotationChecksTheReviewedDetailNameAndUnit](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/QuotationCopyTest.kt#L406) | PASS |
| focused | [arabicWalkInCopyRetiresRevokedDirectoryOnce](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/QuotationCopyTest.kt#L455) | PASS |
| focused | [arabicWalkInIsCurrentOnlyAfterExplicitChoice](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/QuotationCopyTest.kt#L315) | PASS |
| focused | [closingWhileCheckingCancelsCopy](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/QuotationCopyTest.kt#L636) | PASS |
| focused | [customerDetailForbiddenRetiresArabicReview](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/QuotationCopyTest.kt#L201) | PASS |
| focused | [customerDetailForbiddenRetiresEnglishReview](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/QuotationCopyTest.kt#L200) | PASS |
| focused | [customerDetailUnauthorizedRetiresArabicReview](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/QuotationCopyTest.kt#L202) | PASS |
| focused | [deniedArabicDraftAndReplaceDialogUseOnlyCurrentDirectoryNames](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/QuotationCopyTest.kt#L245) | PASS |
| focused | [deniedEnglishDraftAndReplaceDialogUseOnlyCurrentDirectoryNames](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/QuotationCopyTest.kt#L244) | PASS |
| focused | [directoryDisplayNameAndLocalizedDetailAreVerifiedAgainstTheirOwnFields](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/QuotationCopyTest.kt#L387) | PASS |
| focused | [emptyBasketRedactsLinkedCustomTitleUntilThatRowReturns](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/QuotationCopyTest.kt#L289) | PASS |
| focused | [englishWalkInCopyRetiresRevokedDirectoryOnce](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/QuotationCopyTest.kt#L454) | PASS |
| focused | [englishWalkInIsCurrentOnlyAfterExplicitChoice](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/QuotationCopyTest.kt#L314) | PASS |
| focused | [expirySessionReplacementAndDraftEditDuringVerificationDenyHandoff](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/QuotationCopyTest.kt#L433) | PASS |
| focused | [foreignOrLateWalkInBootstrapCannotRetireCurrentDirectory](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/QuotationCopyTest.kt#L525) | PASS |
| focused | [liveCopyRechecksEveryTapAndRetriesWithTheReviewedText](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/QuotationCopyTest.kt#L168) | PASS |
| focused | [missingCustomerGrantAtBootstrapRetiresArabicReview](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/QuotationCopyTest.kt#L203) | PASS |
| focused | [missingDirectoryRowRetiresReviewWithoutChangingTheSale](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/QuotationCopyTest.kt#L357) | PASS |
| focused | [offlineOrExpiredCannotCopyWithoutARead](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/QuotationCopyTest.kt#L420) | PASS |
| focused | [pausingAndResumingDuringVerificationRequiresANewTap](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/QuotationCopyTest.kt#L619) | PASS |
| focused | [pilotResumeRetiresQuotationEvenWhenTheLeaseSummaryIsUnchanged](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/QuotationCopyTest.kt#L565) | PASS |
| focused | [quotationOpenedDuringPilotRefreshRetiresWhenTheReadCompletes](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/QuotationCopyTest.kt#L598) | PASS |
| focused | [regrantBeforeTheNextFrameCannotRestoreAReviewedName](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/QuotationCopyTest.kt#L371) | PASS |
| focused | [samePartyCanRetryAfterTransientCustomerReadFailure](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/QuotationCopyTest.kt#L344) | PASS |
| focused | [walkInNeedsNoCustomerReadOrPostingGrant](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/QuotationCopyTest.kt#L555) | PASS |

## RegisterHostTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| controls6 | [connectivityTracksOnlyTheCurrentNetworkAndDisposesBothScopes](harness/RegisterHostTest.kt#L137) | PASS |
| controls6 | [emailArabic](harness/RegisterHostTest.kt#L69) | PASS |
| controls6 | [emailEnglish](harness/RegisterHostTest.kt#L70) | PASS |
| controls6 | [launcherPolicyForCurrentShellFlags](harness/RegisterHostTest.kt#L58) | PASS |
| controls6 | [legacyWrapperIsRtlInLightAndDark](harness/RegisterHostTest.kt#L121) | PASS |
| controls6 | [unconfiguredFullArabic](harness/RegisterHostTest.kt#L102) | PASS |
| controls6 | [unconfiguredFullEnglish](harness/RegisterHostTest.kt#L103) | PASS |
| controls6 | [unconfiguredStaffArabic](harness/RegisterHostTest.kt#L100) | PASS |
| controls6 | [unconfiguredStaffEnglish](harness/RegisterHostTest.kt#L101) | PASS |

## RegisterInvoiceTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| controls6 | [cashChangeArabic](harness/RegisterInvoiceTest.kt#L121) | PASS |
| controls6 | [cashChangeEnglish](harness/RegisterInvoiceTest.kt#L122) | PASS |
| controls6 | [invoiceMatchArabic](harness/RegisterInvoiceTest.kt#L149) | PASS |
| controls6 | [invoiceMatchEnglish](harness/RegisterInvoiceTest.kt#L150) | PASS |

## RegisterRotationTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| controls6 | [configurationArabic](harness/RegisterRotationTest.kt#L32) | PASS |
| controls6 | [configurationEnglish](harness/RegisterRotationTest.kt#L33) | PASS |

## RestoredWorkspaceOpenTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [afterHealthCompletes](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/RestoredWorkspaceOpenTest.kt#L67) | PASS |
| focused | [captureAuthorityTracksIdentityAndGenerationButAllowsRefresh](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/RestoredWorkspaceOpenTest.kt#L432) | PASS |
| focused | [delayedMerchantDenialLocksRecreatedShellAndClosesRetainedRepository](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/RestoredWorkspaceOpenTest.kt#L75) | PASS |
| focused | [disposalDuringSettingsCannotPublish](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/RestoredWorkspaceOpenTest.kt#L383) | PASS |
| focused | [disposalWhileWaitingCannotDispatchOrPublish](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/RestoredWorkspaceOpenTest.kt#L380) | PASS |
| focused | [duringHealthTransaction](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/RestoredWorkspaceOpenTest.kt#L68) | PASS |
| focused | [liveProfileConfirmsSignOutAndKeepsTheQueuedSaleForItsOwner](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/RestoredWorkspaceOpenTest.kt#L78) | PASS |
| focused | [normalStartup](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/RestoredWorkspaceOpenTest.kt#L70) | PASS |
| focused | [recreationRetainsDraftAndOneLiveRepositoryUntilScopeExit](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/RestoredWorkspaceOpenTest.kt#L73) | PASS |
| focused | [refreshWhileWaitingUsesFreshToken](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/RestoredWorkspaceOpenTest.kt#L381) | PASS |
| focused | [replacementDuringSettingsCannotPublish](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/RestoredWorkspaceOpenTest.kt#L382) | PASS |
| focused | [replacementWhileWaitingCannotDispatchOrPublish](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/RestoredWorkspaceOpenTest.kt#L379) | PASS |
| focused | [shortOverlap](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/RestoredWorkspaceOpenTest.kt#L71) | PASS |
| focused | [signedInWorkspaceTracksValidatedNetworkWithoutEnablingOfflineSales](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/RestoredWorkspaceOpenTest.kt#L81) | PASS |

## Round2NavigationTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [activeBasketAndAuthGuards_preservedAcrossProfileAndSettingsTransitions](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/Round2NavigationTest.kt#L216) | PASS |
| focused | [directSettings_returnsExactOriginOnBack](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/Round2NavigationTest.kt#L85) | PASS |
| focused | [entryOrigin_to_profile_to_settings_backReturnsProfileThenOrigin](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/Round2NavigationTest.kt#L18) | PASS |
| focused | [nonRootOrigin_to_profile_to_settings_backReturnsProfileThenOriginThenHome](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/Round2NavigationTest.kt#L48) | PASS |
| focused | [repeatedProfileSettingsNavigation_avoidsStackCycles](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/Round2NavigationTest.kt#L136) | PASS |
| focused | [repeatedSettingsProfileNavigation_startingAtSettings_avoidsStackCycles](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/Round2NavigationTest.kt#L167) | PASS |
| focused | [reselectingCurrentScreen_isNoOp](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/Round2NavigationTest.kt#L198) | PASS |
| focused | [tcNav01_rootToSettings_toProfile_backReturnsSettingsThenOrigin](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/Round2NavigationTest.kt#L111) | PASS |

## SaleCurrencyComposeTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [arabicIls](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/SaleCurrencyComposeTest.kt#L45) | PASS |
| focused | [arabicJod](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/SaleCurrencyComposeTest.kt#L43) | PASS |
| focused | [englishIls](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/SaleCurrencyComposeTest.kt#L44) | PASS |
| focused | [englishJod](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/SaleCurrencyComposeTest.kt#L42) | PASS |
| focused | [mixedBasketArabic](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/SaleCurrencyComposeTest.kt#L93) | PASS |
| focused | [mixedBasketEnglish](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/SaleCurrencyComposeTest.kt#L92) | PASS |

## SaleStockNoticeTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [phone](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/SaleStockNoticeTest.kt#L43) | PASS |
| focused | [tablet](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/SaleStockNoticeTest.kt#L45) | PASS |

## SettlementTargetsAndPaymentAllocationTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [scopedSettlement_aRecoveryWithMissingPartyOrKeyMustNotReuseOrExposeAmounts](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/SettlementTargetsAndPaymentAllocationTest.kt#L776) | PASS |
| focused | [scopedSettlement_customerSwitchCannotCarryAnEarlierAllocation](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/SettlementTargetsAndPaymentAllocationTest.kt#L752) | PASS |
| focused | [scopedSettlement_errorsDoNotRevealRawProviderContentOrOperationReferences](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/SettlementTargetsAndPaymentAllocationTest.kt#L722) | PASS |
| focused | [scopedSettlement_rejectsAResponseForADifferentParty](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/SettlementTargetsAndPaymentAllocationTest.kt#L733) | PASS |
| focused | [scopedSettlement_showBothRemaindersAndBlockStaleOrExcessAmounts](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/SettlementTargetsAndPaymentAllocationTest.kt#L803) | PASS |
| focused | [testContinuationSemantics_emptyTargetsWithHasMoreTrue_doesNotClaimDebtFree](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/SettlementTargetsAndPaymentAllocationTest.kt#L448) | PASS |
| focused | [testCrossPartyOrOverTargetServer422_surfacesErrorTruthfully](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/SettlementTargetsAndPaymentAllocationTest.kt#L559) | PASS |
| focused | [testCustomerPaymentCollectionDialog_jodThreeDecimals_andNullableBalance](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/SettlementTargetsAndPaymentAllocationTest.kt#L1074) | PASS |
| focused | [testCustomerPaymentCollectionDialog_rendersTargetsAndSelectsAllocation](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/SettlementTargetsAndPaymentAllocationTest.kt#L861) | PASS |
| focused | [testCustomerPaymentCollectionDialog_showsContinuationBannerWhenEmptyWithHasMore](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/SettlementTargetsAndPaymentAllocationTest.kt#L917) | PASS |
| focused | [testCustomerPaymentCollectionDialog_showsUnappliedNoticeWhenNoTargetsSelected](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/SettlementTargetsAndPaymentAllocationTest.kt#L833) | PASS |
| focused | [testCustomerPaymentRecord_withMixedAllocationsAndUnallocatedSurplus](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/SettlementTargetsAndPaymentAllocationTest.kt#L218) | PASS |
| focused | [testCustomerSettlementTargetsWireContract_parsesTargetsAndExactTotals](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/SettlementTargetsAndPaymentAllocationTest.kt#L126) | PASS |
| focused | [testDuplicateTargetRejection_failsLocallyWithoutNetwork](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/SettlementTargetsAndPaymentAllocationTest.kt#L526) | PASS |
| focused | [testOfflineAndProductionRepository_fractionalGoodsReceipt_lossless2_5Units](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/SettlementTargetsAndPaymentAllocationTest.kt#L1202) | PASS |
| focused | [testOverAllocationRejection_failsLocallyWithoutNetwork](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/SettlementTargetsAndPaymentAllocationTest.kt#L493) | PASS |
| focused | [testPaySupplierDialog_jodThreeDecimals_andNullableBalance](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/SettlementTargetsAndPaymentAllocationTest.kt#L1138) | PASS |
| focused | [testPaySupplierDialog_rendersPurchaseTargetAndConfirmsExact](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/SettlementTargetsAndPaymentAllocationTest.kt#L981) | PASS |
| focused | [testPaySupplierDialog_showsContinuationBannerWhenEmptyWithHasMore](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/SettlementTargetsAndPaymentAllocationTest.kt#L1038) | PASS |
| focused | [testPaySupplierDialog_showsUnappliedNoticeWhenNoTargetsSelected](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/SettlementTargetsAndPaymentAllocationTest.kt#L953) | PASS |
| focused | [testProductCatalog_truthfulHasMore_rendersPartialNoticeAndBanner](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/SettlementTargetsAndPaymentAllocationTest.kt#L1288) | PASS |
| focused | [testProductSearchErrorRetry_triggersCallback_inCatalog](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/SettlementTargetsAndPaymentAllocationTest.kt#L1317) | PASS |
| focused | [testProductSearchErrorRetry_triggersCallback_inNewSale](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/SettlementTargetsAndPaymentAllocationTest.kt#L1345) | PASS |
| focused | [testProductionRepository_strictCurrencyScaleNormalization_andExcessPrecisionRejection](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/SettlementTargetsAndPaymentAllocationTest.kt#L1252) | PASS |
| focused | [testRoomOutboxDurabilityReopen_preservesEncryptedAllocationsAndKey](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/SettlementTargetsAndPaymentAllocationTest.kt#L625) | PASS |
| focused | [testSupplierPaymentRecord_withFullAllocation](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/SettlementTargetsAndPaymentAllocationTest.kt#L381) | PASS |
| focused | [testSupplierSettlementTargetsWireContract_parsesPurchaseAndOpeningTargets](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/SettlementTargetsAndPaymentAllocationTest.kt#L297) | PASS |
| focused | [testSupplierTargetsCostPermissionDenied403_failsTruthfully](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/SettlementTargetsAndPaymentAllocationTest.kt#L594) | PASS |
| focused | [testViewModel_loadAndResetCustomerSettlementTargets](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/data/SettlementTargetsAndPaymentAllocationTest.kt#L700) | PASS |

## SharedCatalogSearchAndRetryUiTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [evictedProductShowsWriteOutcomeAndBackInBothLanguages](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/SharedCatalogSearchAndRetryUiTest.kt#L55) | PASS |
| focused | [newSale_compact_enAndAr_categoryCounts_andInvalidationHidesCounts](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/SharedCatalogSearchAndRetryUiTest.kt#L138) | PASS |
| focused | [newSale_wideTablet_enAndAr_searchErrorRetryAndScopeInvalidation](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/SharedCatalogSearchAndRetryUiTest.kt#L192) | PASS |
| focused | [stockAndNewSale_liveSearchRetryAndDemoSearch_viaViewModel](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/SharedCatalogSearchAndRetryUiTest.kt#L271) | PASS |
| focused | [stockScreen_shortViewport_enAndAr_searchZeroResultDoesNotShowCatalogLoadFailure](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/SharedCatalogSearchAndRetryUiTest.kt#L421) | PASS |
| focused | [unresolvedProductEditRequiresExplicitRetryInBothLanguages](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/SharedCatalogSearchAndRetryUiTest.kt#L88) | PASS |

## ShortWindowLayoutTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [focusedCatalogAndExpandedBasketKeepExactTotalAndReviewAtDoubleText](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ShortWindowLayoutTest.kt#L139) | PASS |
| focused | [heldQueryAndLastLineSurviveResizingAndSavedStateRestoration](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ShortWindowLayoutTest.kt#L425) | PASS |
| focused | [independentCartUsesItsOwnHeightAndKeepsFocusedSearchAcrossResizes](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ShortWindowLayoutTest.kt#L246) | PASS |
| focused | [pendingAndLargeAmountsStayReadableAtBothDockHeights](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ShortWindowLayoutTest.kt#L344) | PASS |
| focused | [quantityEditorAppliesFromFocusedInputWithShortDisplayInBothDirections](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ShortWindowLayoutTest.kt#L479) | PASS |
| focused | [swipeToAnotherMatchWithShortKeyboardInArabic](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ShortWindowLayoutTest.kt#L602) | PASS |
| focused | [swipeToAnotherMatchWithShortKeyboardInEnglish](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ShortWindowLayoutTest.kt#L604) | PASS |
| focused | [wrappedDialogActionsRemainReachableAtDoubleText](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ShortWindowLayoutTest.kt#L550) | PASS |

## SplitCartFitTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [fractionalPixelThresholdsPreserveFullEditorAndOneCheckout](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/SplitCartFitTest.kt#L67) | PASS |
| focused | [largeArabic](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/SplitCartFitTest.kt#L62) | PASS |
| focused | [largeEnglish](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/SplitCartFitTest.kt#L61) | PASS |
| focused | [regularArabic](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/SplitCartFitTest.kt#L60) | PASS |
| focused | [regularEnglish](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/SplitCartFitTest.kt#L59) | PASS |
| focused | [wrappedArabic](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/SplitCartFitTest.kt#L64) | PASS |
| focused | [wrappedEnglish](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/SplitCartFitTest.kt#L63) | PASS |

## StaffKeyboardHandlingTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [mfaScreen_imeDoneAction_submitsCodeSafely](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffKeyboardHandlingTest.kt#L77) | PASS |
| focused | [mfaScreen_recoveryMode_imeDoneAction_submitsRecoveryCodeSafely](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffKeyboardHandlingTest.kt#L113) | PASS |
| focused | [signInScreen_imeActionsAndTransientMemoryClearing_verified](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffKeyboardHandlingTest.kt#L27) | PASS |

## StaffOutboxRecoveryComposeTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [asyncStaleHealthResultFromOtherCompany_neverDisplayedAfterSwitch](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffOutboxRecoveryComposeTest.kt#L796) | PASS |
| focused | [corrupt_rendersFriendlyMessage_showsRetry](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffOutboxRecoveryComposeTest.kt#L179) | PASS |
| focused | [encryptedLocked_rendersFriendlyMessage_showsRetry](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffOutboxRecoveryComposeTest.kt#L117) | PASS |
| focused | [healthInspection_doesNotIncrementActiveIntentSeq_doesNotInvalidateCatalogJobs](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffOutboxRecoveryComposeTest.kt#L877) | PASS |
| focused | [isRetrying_disablesRetryButton](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffOutboxRecoveryComposeTest.kt#L234) | PASS |
| focused | [keyUnavailable_rendersFriendlyMessage_showsRetry](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffOutboxRecoveryComposeTest.kt#L151) | PASS |
| focused | [legacyPlaintext_rendersFriendlyBilingualMessages_preservesBanner_noConvertButton](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffOutboxRecoveryComposeTest.kt#L66) | PASS |
| focused | [mixedQueue_rendersFriendlyMessage_showsRetry](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffOutboxRecoveryComposeTest.kt#L207) | PASS |
| focused | [multiCompanyReadReady_healthLegacy_openCompanySelection_thenCancel_restoresWarningAndRetry_catalogNotBlocked](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffOutboxRecoveryComposeTest.kt#L686) | PASS |
| focused | [preAuth_invocation_triggerScopedOutboxHealth_and_retryOutboxHealth_executeZeroInspectorQueries](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffOutboxRecoveryComposeTest.kt#L636) | PASS |
| focused | [staffWorkspaceViewModel_companyALegacy_doesNotBlockCompanyBLoginAndReadReady](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffOutboxRecoveryComposeTest.kt#L432) | PASS |
| focused | [staffWorkspaceViewModel_generationBarrier_cancelsAndIgnoresStaleHealthResultOnLogout](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffOutboxRecoveryComposeTest.kt#L503) | PASS |
| focused | [staffWorkspaceViewModel_retryHealth_updatesReadReadyStateWhenResolved](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffOutboxRecoveryComposeTest.kt#L567) | PASS |
| focused | [staffWorkspaceViewModel_withHealthyOutbox_transitionsToReadReady_andSetsQueueProcessingReadyTrue](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffOutboxRecoveryComposeTest.kt#L326) | PASS |
| focused | [staffWorkspaceViewModel_withLegacyOutbox_retainsReadReady_setsQueueProcessingReadyFalse_preservesCatalog](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffOutboxRecoveryComposeTest.kt#L378) | PASS |
| focused | [workspaceScreen_withOutboxRecoveryBanner_preservesReadCatalog](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffOutboxRecoveryComposeTest.kt#L260) | PASS |

## StaffWorkspaceComposeTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [companySelectScreen_rendersCompanies_andClicksItem](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceComposeTest.kt#L201) | PASS |
| focused | [companySelectScreen_showsCancelWhenActiveCompanyExists_andLogoutOtherwise](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceComposeTest.kt#L431) | PASS |
| focused | [deniedBannerSwitchesLanguageWithoutResubmittingAndClearsOnReset](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceComposeTest.kt#L73) | PASS |
| focused | [englishSignInShowsAccountTitleAndActualBuildVersion](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceComposeTest.kt#L149) | PASS |
| focused | [languageSurvivesRecreationAndMerchantToggleWithoutSessionData](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceComposeTest.kt#L45) | PASS |
| focused | [mfaScreen_fitsConstrainedHeightWithInlineError](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceComposeTest.kt#L499) | PASS |
| focused | [mfaScreen_rendersMutuallyExclusiveChips_andSubmits](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceComposeTest.kt#L164) | PASS |
| focused | [signInScreen_fitsConstrainedHeightWithInlineError](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceComposeTest.kt#L459) | PASS |
| focused | [signInScreen_rendersInputs_andSubmitsCredentials](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceComposeTest.kt#L106) | PASS |
| focused | [statusScreens_renderTruthfulState](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceComposeTest.kt#L352) | PASS |
| focused | [traderRepositoryLoadFailedScreen_rendersLocalizedMessage_andActions](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceComposeTest.kt#L537) | PASS |
| focused | [workspaceScreen_rendersCustomersTab](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceComposeTest.kt#L306) | PASS |
| focused | [workspaceScreen_rendersProductsTab_andHeaders](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceComposeTest.kt#L231) | PASS |
| focused | [workspaceScreen_unassignedTaxRate_rendersTruthfulCopy](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceComposeTest.kt#L375) | PASS |

## StaffWorkspaceViewModelTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [authDenial401_clearsDataImmediately_andLocksSession](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L458) | PASS |
| focused | [cancelledLogoutClearsBusyFlagAndRemainsLocked](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L1073) | PASS |
| focused | [companySelection_multipleMemberships_selectingCompanyTransitionsToReadReady](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L291) | PASS |
| focused | [companySwitch_delayedResponseFromOldCompany_isDiscardedAndDoesNotRepopulate](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L484) | PASS |
| focused | [createOnlyStaffNeverRequestDirectoryDuringRestoreSearchOrSelection](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L131) | PASS |
| focused | [customerDirectory_searchQuery_dispatchesQueryAndUpdatesList](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L387) | PASS |
| focused | [customerSelector_authDenied401_locksUiAndClearsSelectionsAndLists](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L1200) | PASS |
| focused | [customerSelector_forbidden403_locksUiAndClearsSelectionsAndLists](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L1242) | PASS |
| focused | [customerSelector_loadMore_authDenied401_locksUiAndClearsSelectionsAndLists](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L1335) | PASS |
| focused | [deduplication_submittingDuplicateLoginIgnored](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L535) | PASS |
| focused | [deniedLoginSurvivesLanguageChangesUntilReset](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L1507) | PASS |
| focused | [happyLogin_singleCompany_transitionsToReadReady_andClearsTransientMemory](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L175) | PASS |
| focused | [login_requiresMfa_thenFreshRetrySucceeds_andClearsTransientMemory](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L207) | PASS |
| focused | [logout_cancelsJobs_wipesListsAndCredentials_handlesRemoteFailureSafely](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L509) | PASS |
| focused | [merchantDenialRejectsStaleNotificationThenClearsWorkspace](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L427) | PASS |
| focused | [mfaMode_mutualExclusivity_totpVsRecovery](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L255) | PASS |
| focused | [preferenceToggles_languageAndTheme](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L558) | PASS |
| focused | [productList_deduplicatesItemsWithSameId](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L960) | PASS |
| focused | [productSelector_authDenied401_locksUiAndClearsSelectionsAndLists](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L1123) | PASS |
| focused | [productSelector_forbidden403_locksUiAndClearsSelectionsAndLists](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L1164) | PASS |
| focused | [productSelector_loadMore_authDenied401_locksUiAndClearsSelectionsAndLists](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L1282) | PASS |
| focused | [productSelector_obsoleteFirstPage_afterCompanySwitch_discardedWithoutLockingFreshCompany](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L1392) | PASS |
| focused | [productSelector_obsoleteLoadMore_afterCompanySwitch_discardedWithoutLockingFreshCompany](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L1426) | PASS |
| focused | [productSelector_sessionExpired_locksSafelyWithoutRawDetails](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L1475) | PASS |
| focused | [readListAndPagination_productCatalog_loadsInitialAndNextPage](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L332) | PASS |
| focused | [realCoordinator_http403Forbidden_locksCoordinator_wipesScopedListsAndResetsSpinners](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L789) | PASS |
| focused | [realCoordinator_mfaRetry_freshChallengeAcquiredWithExactNonce_badCodeFailsAndCorrectRetrySucceeds](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L698) | PASS |
| focused | [realCoordinator_signIn_wireChallengeToLoginToBootstrapToProductsCustomers_andPersistsSession](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L624) | PASS |
| focused | [realCoordinator_signIn_withRememberSessionFalse_staysSessionOnlyWithoutPersistingToDisk](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L911) | PASS |
| focused | [realCoordinator_trackedLogout_purgesDiskAndDeniesUIReads](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L850) | PASS |
| focused | [restoreSession_notFound_transitionsToSignIn](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L157) | PASS |
| focused | [restoreSession_success_transitionsToReadReady_andLoadsData](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L104) | PASS |
| focused | [restoredSession_companySwitch_showsHonestReAuth_andCancelReturnsToReadReady](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L991) | PASS |
| focused | [signInShowsBilingualInitializationCategoriesWithoutLeakingServerDetails](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L1536) | PASS |
| focused | [storageCompositionCanBeRetriedWithoutChangingConfiguration](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L1086) | PASS |
| focused | [uncertainLogoutLocksInsteadOfClaimingSignedOut](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L1059) | PASS |
| focused | [unconfiguredOrigin_setsUnconfiguredPhase](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L92) | PASS |
| focused | [unexpectedLoginFailureDoesNotExposeExceptionInEnglishUi](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/ui/staff/StaffWorkspaceViewModelTest.kt#L1107) | PASS |

## WarehouseAvailabilityIntegrityTest

| Batch · المجموعة | Source method · الاختبار | Result · النتيجة |
| --- | --- | --- |
| focused | [searchRowUsesCatalogStockAndUnitAndScansStillRequireVerifiedUnits](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/WarehouseAvailabilityIntegrityTest.kt#L265) | PASS |
| focused | [splitWarehouseRestoredAvailabilityGovernsCatalogAddBarcodeScanRowEnablementAndIncrementAcrossUnits](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/WarehouseAvailabilityIntegrityTest.kt#L333) | PASS |
| focused | [splitWarehouseUnselectedBoxRowDisablesWhenRemainingBaseLessThanBoxConversionAndInverseHigherWarehouseWorks](https://github.com/Bassamalsaqqa/small-trader-android/blob/f1b5baf9f1b0ace5b579fc4d56bc96f603b926e4/app/src/test/java/com/example/WarehouseAvailabilityIntegrityTest.kt#L502) | PASS |
