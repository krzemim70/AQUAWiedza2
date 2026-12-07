<?php

namespace App\Filament;

use App\Domain\Campaigns\Models\AdSlotMode;
use App\Domain\Campaigns\Models\CampaignState;
use App\Domain\IdentityAccess\Models\Tier;
use App\Domain\KnowledgeBase\Models\Area;
use App\Domain\KnowledgeBase\Models\RecordSpecStatus;
use App\Domain\Shops\Models\FeaturedOfferState;
use App\Domain\Shops\Models\FeaturedPlacement;
use App\Domain\Shops\Models\FeaturedSource;
use App\Domain\Shops\Models\OfferState;
use App\Domain\Shops\Models\OrderState;
use App\Domain\Shops\Models\ShopProfile;
use App\Domain\Shops\Models\ShopState;
use App\Domain\Shops\Services\Models\ServiceOfferState;
use App\Domain\Shops\Services\Models\ServicePhotoVerificationState;
use App\Domain\Shops\Services\Models\ServiceRequestState;
use Filament\Support\Icons\Heroicon;

/** Spójna mapa kolorów i ikon Heroicon dla stanów domenowych w tabelach i kartach obu paneli. */
final class StatusBadges
{
    public static function color(mixed $state): string
    {
        return match (true) {
            $state instanceof OrderState => match ($state) {
                OrderState::New, OrderState::AwaitingCustomer => 'warning',
                OrderState::Confirmed => 'info',
                OrderState::Paid => 'primary',
                OrderState::Preparing => 'info',
                OrderState::Ready, OrderState::PickedUp => 'success',
                OrderState::Shipped => 'info',
                OrderState::Rejected => 'danger',
                OrderState::Closed => 'gray',
            },
            $state instanceof ShopState => match ($state) {
                ShopState::Verification => 'warning',
                ShopState::Preparation => 'info',
                ShopState::Active => 'success',
                ShopState::Suspended => 'danger',
                ShopState::Ended => 'gray',
            },
            $state instanceof OfferState => match ($state) {
                OfferState::Draft => 'gray',
                OfferState::Published => 'success',
                OfferState::Expired => 'warning',
                OfferState::Withdrawn => 'danger',
            },
            $state instanceof FeaturedOfferState => match ($state) {
                FeaturedOfferState::Active => 'success',
                FeaturedOfferState::Ended => 'gray',
            },
            $state instanceof FeaturedPlacement => match ($state) {
                FeaturedPlacement::Home => 'primary',
                FeaturedPlacement::Category => 'info',
                FeaturedPlacement::Product => 'warning',
                FeaturedPlacement::All => 'success',
            },
            $state instanceof FeaturedSource => match ($state) {
                FeaturedSource::Admin => 'info',
                FeaturedSource::Paid => 'primary',
            },
            $state instanceof ShopProfile => match ($state) {
                ShopProfile::Shop => 'info',
                ShopProfile::ServiceProvider => 'warning',
                ShopProfile::Both => 'primary',
            },
            $state instanceof ServiceOfferState => match ($state) {
                ServiceOfferState::Draft => 'gray',
                ServiceOfferState::PendingModeration => 'warning',
                ServiceOfferState::Published => 'success',
                ServiceOfferState::Rejected => 'danger',
                ServiceOfferState::Withdrawn => 'gray',
            },
            $state instanceof ServicePhotoVerificationState => match ($state) {
                ServicePhotoVerificationState::Pending => 'warning',
                ServicePhotoVerificationState::Approved => 'success',
                ServicePhotoVerificationState::Rejected => 'danger',
            },
            $state instanceof ServiceRequestState => match ($state) {
                ServiceRequestState::New => 'warning',
                ServiceRequestState::Accepted => 'info',
                ServiceRequestState::Completed => 'success',
                ServiceRequestState::Rejected => 'danger',
                ServiceRequestState::Cancelled => 'gray',
            },
            $state instanceof RecordSpecStatus => match ($state) {
                RecordSpecStatus::Draft => 'warning',
                RecordSpecStatus::Verified => 'success',
                RecordSpecStatus::Disabled => 'danger',
            },
            $state instanceof CampaignState => match ($state) {
                CampaignState::Draft => 'gray',
                CampaignState::Published => 'success',
                CampaignState::Ended => 'danger',
            },
            $state instanceof AdSlotMode => match ($state) {
                AdSlotMode::OwnOnly => 'info',
                AdSlotMode::ExternalOnly => 'warning',
                AdSlotMode::OwnThenExternal => 'primary',
            },
            $state instanceof Area => match ($state) {
                Area::Fauna => 'info',
                Area::Flora => 'success',
                Area::Equipment => 'primary',
                Area::Decorations => 'gray',
                Area::Care => 'warning',
            },
            $state instanceof Tier => match ($state) {
                Tier::Drop => 'gray',
                Tier::Tank => 'info',
                Tier::Fishroom => 'primary',
            },
            default => 'gray',
        };
    }

    public static function icon(mixed $state): ?Heroicon
    {
        return match (true) {
            $state instanceof OrderState => match ($state) {
                OrderState::New => Heroicon::OutlinedSparkles,
                OrderState::AwaitingCustomer => Heroicon::OutlinedUserCircle,
                OrderState::Confirmed => Heroicon::OutlinedClock,
                OrderState::Paid => Heroicon::OutlinedBanknotes,
                OrderState::Preparing => Heroicon::OutlinedCube,
                OrderState::Ready => Heroicon::OutlinedShoppingBag,
                OrderState::Shipped => Heroicon::OutlinedTruck,
                OrderState::PickedUp => Heroicon::OutlinedCheckBadge,
                OrderState::Rejected => Heroicon::OutlinedXCircle,
                OrderState::Closed => Heroicon::OutlinedArchiveBox,
            },
            $state instanceof ShopState => match ($state) {
                ShopState::Verification => Heroicon::OutlinedClock,
                ShopState::Preparation => Heroicon::OutlinedWrenchScrewdriver,
                ShopState::Active => Heroicon::OutlinedCheckCircle,
                ShopState::Suspended => Heroicon::OutlinedPauseCircle,
                ShopState::Ended => Heroicon::OutlinedArchiveBox,
            },
            $state instanceof OfferState => match ($state) {
                OfferState::Draft => Heroicon::OutlinedPencilSquare,
                OfferState::Published => Heroicon::OutlinedCheckCircle,
                OfferState::Expired => Heroicon::OutlinedClock,
                OfferState::Withdrawn => Heroicon::OutlinedNoSymbol,
            },
            $state instanceof FeaturedOfferState => match ($state) {
                FeaturedOfferState::Active => Heroicon::OutlinedCheckCircle,
                FeaturedOfferState::Ended => Heroicon::OutlinedNoSymbol,
            },
            $state instanceof FeaturedPlacement => match ($state) {
                FeaturedPlacement::Home => Heroicon::OutlinedHome,
                FeaturedPlacement::Category => Heroicon::OutlinedSquares2x2,
                FeaturedPlacement::Product => Heroicon::OutlinedTag,
                FeaturedPlacement::All => Heroicon::OutlinedStar,
            },
            $state instanceof FeaturedSource => match ($state) {
                FeaturedSource::Admin => Heroicon::OutlinedShieldCheck,
                FeaturedSource::Paid => Heroicon::OutlinedBanknotes,
            },
            $state instanceof ShopProfile => match ($state) {
                ShopProfile::Shop => Heroicon::OutlinedBuildingStorefront,
                ShopProfile::ServiceProvider => Heroicon::OutlinedWrenchScrewdriver,
                ShopProfile::Both => Heroicon::OutlinedSquares2x2,
            },
            $state instanceof ServiceOfferState => match ($state) {
                ServiceOfferState::Draft => Heroicon::OutlinedPencilSquare,
                ServiceOfferState::PendingModeration => Heroicon::OutlinedClock,
                ServiceOfferState::Published => Heroicon::OutlinedCheckCircle,
                ServiceOfferState::Rejected => Heroicon::OutlinedXCircle,
                ServiceOfferState::Withdrawn => Heroicon::OutlinedNoSymbol,
            },
            $state instanceof ServicePhotoVerificationState => match ($state) {
                ServicePhotoVerificationState::Pending => Heroicon::OutlinedClock,
                ServicePhotoVerificationState::Approved => Heroicon::OutlinedCheckCircle,
                ServicePhotoVerificationState::Rejected => Heroicon::OutlinedXCircle,
            },
            $state instanceof ServiceRequestState => match ($state) {
                ServiceRequestState::New => Heroicon::OutlinedSparkles,
                ServiceRequestState::Accepted => Heroicon::OutlinedCheckCircle,
                ServiceRequestState::Completed => Heroicon::OutlinedCheckBadge,
                ServiceRequestState::Rejected => Heroicon::OutlinedXCircle,
                ServiceRequestState::Cancelled => Heroicon::OutlinedNoSymbol,
            },
            $state instanceof RecordSpecStatus => match ($state) {
                RecordSpecStatus::Draft => Heroicon::OutlinedClock,
                RecordSpecStatus::Verified => Heroicon::OutlinedCheckBadge,
                RecordSpecStatus::Disabled => Heroicon::OutlinedExclamationTriangle,
            },
            $state instanceof CampaignState => match ($state) {
                CampaignState::Draft => Heroicon::OutlinedPencilSquare,
                CampaignState::Published => Heroicon::OutlinedMegaphone,
                CampaignState::Ended => Heroicon::OutlinedNoSymbol,
            },
            $state instanceof AdSlotMode => match ($state) {
                AdSlotMode::OwnOnly => Heroicon::OutlinedPhoto,
                AdSlotMode::ExternalOnly => Heroicon::OutlinedRectangleGroup,
                AdSlotMode::OwnThenExternal => Heroicon::OutlinedSquares2x2,
            },
            $state instanceof Area => match ($state) {
                Area::Fauna => Heroicon::OutlinedHeart,
                Area::Flora => Heroicon::OutlinedSparkles,
                Area::Equipment => Heroicon::OutlinedWrenchScrewdriver,
                Area::Decorations => Heroicon::OutlinedCube,
                Area::Care => Heroicon::OutlinedBeaker,
            },
            $state instanceof Tier => match ($state) {
                Tier::Drop => Heroicon::OutlinedUser,
                Tier::Tank => Heroicon::OutlinedCube,
                Tier::Fishroom => Heroicon::OutlinedStar,
            },
            default => null,
        };
    }
}
