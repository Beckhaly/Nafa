<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Clôture d'exercice : fige les chiffres de l'exercice courant et ouvre le suivant.
 * La caisse reste tenue par exercice (flux nets) : le solde de l'exercice suivant
 * démarre donc naturellement sur le cumul, aucune écriture de report n'est nécessaire.
 */
class ExerciceController extends Controller
{
    public function recapitulatif(int $annee)
    {
        return response()->json($this->calculerRecap($annee));
    }

    public function cloturer(Request $request, int $annee)
    {
        $courant = (int) DB::table('parametres')->where('id', 1)->value('exercice_courant');
        if ($annee !== $courant) {
            return response()->json(['message' => "Seul l'exercice courant ({$courant}) peut être clôturé."], 422);
        }

        return DB::transaction(function () use ($request, $annee) {
            if (DB::table('clotures_exercices')->where('exercice', $annee)->lockForUpdate()->exists()) {
                return response()->json(['message' => "L'exercice {$annee} est déjà clôturé."], 409);
            }

            $recap = $this->calculerRecap($annee);

            DB::table('clotures_exercices')->insert([
                'exercice'          => $annee,
                'report_ouverture'  => $recap['report_ouverture'],
                'total_recettes'    => $recap['total_recettes'],
                'total_depenses'    => $recap['total_depenses'],
                'solde_final'       => $recap['solde_final'],
                'taux_recouvrement' => $recap['cotisations']['taux_recouvrement'],
                'impayes'           => $recap['cotisations']['impayes'],
                'cloture_par'       => $request->user()->id,
            ]);
            DB::table('parametres')->where('id', 1)->update(['exercice_courant' => $annee + 1]);
            DB::table('caisse')->insertOrIgnore(['exercice' => $annee + 1, 'solde' => 0]);

            DB::table('audit_log')->insert([
                'action'     => 'CLOTURE_EXERCICE',
                'table_name' => 'clotures_exercices',
                'record_id'  => $annee,
                'montant'    => $recap['solde_final'],
                'user_id'    => $request->user()->id,
                'details'    => json_encode($recap),
            ]);

            return response()->json(['exercice_cloture' => $annee, 'exercice_courant' => $annee + 1]);
        });
    }

    private function calculerRecap(int $annee): array
    {
        $recettes = DB::table('caisse_mouvements')
            ->where('exercice', $annee)->where('type', 'credit')->where('annule', 0)
            ->selectRaw("COALESCE(type_recette, 'autre') AS type_recette, SUM(montant) AS montant, COUNT(*) AS nb")
            ->groupBy('type_recette')->orderByDesc('montant')->get()
            ->map(fn ($r) => ['type_recette' => $r->type_recette, 'montant' => (float) $r->montant, 'nb' => (int) $r->nb]);

        $depenses = DB::table('caisse_mouvements')
            ->where('exercice', $annee)->where('type', 'debit')->where('annule', 0)
            ->selectRaw('COALESCE(SUM(montant), 0) AS montant, COUNT(*) AS nb')->first();

        $contrib = DB::table('contributions')->where('annee', $annee)
            ->selectRaw('COALESCE(SUM(montant_du), 0) AS du, COALESCE(SUM(montant_paye), 0) AS paye')->first();

        $cexImpayes = DB::table('cotisations_exceptionnelles')->whereIn('statut', ['unpaid', 'partial'])
            ->selectRaw('COALESCE(SUM(montant_du - montant_paye), 0) AS reste, COUNT(*) AS nb')->first();

        $cloture = DB::table('clotures_exercices as c')
            ->leftJoin('users as u', 'u.id', '=', 'c.cloture_par')
            ->where('c.exercice', $annee)
            ->first(['c.cloture_le', 'u.name as cloture_par']);

        return [
            'exercice'         => $annee,
            'report_ouverture' => (float) DB::table('caisse')->where('exercice', '<', $annee)->sum('solde'),
            'recettes'         => $recettes->values(),
            'total_recettes'   => (float) $recettes->sum('montant'),
            'total_depenses'   => (float) $depenses->montant,
            'nb_depenses'      => (int) $depenses->nb,
            'solde_final'      => (float) DB::table('caisse')->where('exercice', '<=', $annee)->sum('solde'),
            'cotisations'      => [
                'du'                => (float) $contrib->du,
                'paye'              => (float) $contrib->paye,
                'impayes'           => (float) $contrib->du - (float) $contrib->paye,
                'taux_recouvrement' => $contrib->du > 0 ? round($contrib->paye / $contrib->du * 100, 2) : null,
            ],
            'cex_impayees'     => ['reste' => (float) $cexImpayes->reste, 'nb' => (int) $cexImpayes->nb],
            'cloture'          => $cloture,
        ];
    }
}
